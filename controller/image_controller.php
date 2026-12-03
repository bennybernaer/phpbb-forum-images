<?php
/**
 * Forum Images. An extension for the phpBB Forum Software package.
 * @copyright (c) 2026 bennybernaer
 * @license GNU General Public License, version 2 (GPL-2.0)
 */

namespace bennybernaer\forumimages\controller;

use bennybernaer\forumimages\service\image_access;
use phpbb\cache\driver\driver_interface as cache_driver;
use phpbb\config\config;
use phpbb\db\driver\driver_interface;
use phpbb\storage\controller\attachment as core_attachment;
use phpbb\storage\provider\local;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class image_controller
{
    public function __construct(
        private config $config,
        private driver_interface $db,
        private image_access $access,
        private cache_driver $cache,
        private core_attachment $core_attachment,
        private string $root_path
    ) {
    }

    public function display(int $id): Response
    {
        if ($id <= 0)
        {
            throw $this->not_found();
        }

        // Always query current records and permissions before consulting any thumbnail cache.
        $sql = 'SELECT a.attach_id, a.topic_id AS attachment_topic_id, a.in_message, a.is_orphan,
                a.physical_filename, a.real_filename, a.extension, a.mimetype, a.filetime,
                p.post_id, p.forum_id, p.topic_id, p.post_visibility,
                t.topic_poster, t.topic_type, t.topic_visibility, t.topic_moved_id, f.forum_password
            FROM ' . ATTACHMENTS_TABLE . ' a
            INNER JOIN ' . POSTS_TABLE . ' p ON p.post_id = a.post_msg_id AND p.topic_id = a.topic_id
            INNER JOIN ' . TOPICS_TABLE . ' t ON t.topic_id = p.topic_id AND t.forum_id = p.forum_id
            INNER JOIN ' . FORUMS_TABLE . ' f ON f.forum_id = p.forum_id
            WHERE a.attach_id = ' . $id . ' AND a.in_message = 0 AND a.is_orphan = 0';
        $result = $this->db->sql_query_limit($sql, 1);
        $row = $this->db->sql_fetchrow($result);
        $this->db->sql_freeresult($result);

        if (!$row || !$this->access->can_view_attachment($row))
        {
            throw $this->not_found();
        }

        // Do not bypass phpBB's optional secure-download policy or remote storage handling.
        if (!empty($this->config['secure_downloads'])
            || ($this->config['storage\\attachment\\provider'] ?? '') !== local::class)
        {
            $response = $this->core_attachment->handle_attachment($id, (string) $row['real_filename']);
            $response->headers->set('Cache-Control', 'private, no-store');
            $response->headers->set('X-Content-Type-Options', 'nosniff');
            return $response;
        }

        $path = $this->local_source((string) $row['physical_filename']);
        if ($path === null)
        {
            throw $this->not_found();
        }

        $mime = image_access::raster_mime((string) $row['mimetype']);
        $info = @getimagesize($path);
        if (!$info || empty($info[0]) || empty($info[1]) || $mime === ''
            || image_access::raster_mime((string) ($info['mime'] ?? '')) !== $mime)
        {
            throw $this->not_found();
        }

        $target_size = max(60, min(400, (int) ($this->config['forumimages_size'] ?? 120) * 2));
        $data = $this->thumbnail($path, $row, $mime, (int) $info[0], (int) $info[1], $target_size);
        $headers = [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; script-src 'none'; object-src 'none'; frame-ancestors 'none'; sandbox",
        ];

        // Preserve animations and use the protected original when resizing is unavailable.
        $response = $data !== null ? new Response($data, 200, $headers) : new BinaryFileResponse($path, 200, $headers, false, null, false, false);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    private function not_found(): NotFoundHttpException
    {
        return new NotFoundHttpException('', null, 0, ['Cache-Control' => 'private, no-store']);
    }

    protected function local_source(string $filename): ?string
    {
        if ($filename === '' || $filename !== basename($filename) || str_contains($filename, '\\')
            || $filename === '.' || $filename === '..' || str_contains($filename, "\0"))
        {
            return null;
        }

        $storage = (string) ($this->config['storage\\attachment\\config\\path'] ?? '');
        if ($storage === '')
        {
            return null;
        }
        $absolute = str_starts_with($storage, '/') || preg_match('~^[a-zA-Z]:[\\\\/]~', $storage);
        $directory = realpath($absolute ? $storage : $this->root_path . $storage);
        if ($directory === false || !is_dir($directory))
        {
            return null;
        }
        $path = realpath($directory . DIRECTORY_SEPARATOR . $filename);
        if ($path === false || dirname($path) !== $directory || !is_file($path) || !is_readable($path))
        {
            return null;
        }
        return $path;
    }

    protected function thumbnail(string $path, array $row, string $mime, int $width, int $height, int $target_size): ?string
    {
        // phpBB's cache driver stores protected, expiring data, never public image files.
        // Bound decoding and cache size. GIF and AVIF keep their original bytes/animation.
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)
            || max($width, $height) <= $target_size || $width * $height > 12000000
            || !function_exists('imagecreatefromstring') || !function_exists('imagecreatetruecolor'))
        {
            return null;
        }
        $stat = @stat($path);
        if (!$stat || $stat['size'] <= 0 || $stat['size'] > 12000000)
        {
            return null;
        }
        $key = '_forumimages_v103_' . hash('sha256', implode('|', [
            $row['attach_id'], $row['filetime'], $path, $stat['size'], $stat['mtime'], $stat['ctime'], $mime, $target_size,
        ]));
        $encoded = $this->cache->get($key);
        if (is_string($encoded) && strlen($encoded) <= 700000)
        {
            $cached = base64_decode($encoded, true);
            if ($cached !== false && $cached !== '')
            {
                return $cached;
            }
        }

        $contents = @file_get_contents($path, false, null, 0, 12000001);
        if ($contents === false || strlen($contents) > 12000000)
        {
            return null;
        }
        $source = @imagecreatefromstring($contents);
        unset($contents);
        if ($source === false)
        {
            return null;
        }
        $scale = min($target_size / $width, $target_size / $height, 1);
        $new_width = max(1, (int) round($width * $scale));
        $new_height = max(1, (int) round($height * $scale));
        $target = imagecreatetruecolor($new_width, $new_height);
        if ($target === false)
        {
            imagedestroy($source);
            return null;
        }
        if ($mime !== 'image/jpeg')
        {
            imagealphablending($target, false);
            imagesavealpha($target, true);
            $transparent = imagecolorallocatealpha($target, 0, 0, 0, 127);
            imagefilledrectangle($target, 0, 0, $new_width, $new_height, $transparent);
        }
        $resampled = imagecopyresampled($target, $source, 0, 0, 0, 0, $new_width, $new_height, $width, $height);
        imagedestroy($source);
        if (!$resampled)
        {
            imagedestroy($target);
            return null;
        }
        ob_start();
        try
        {
            $written = match ($mime) {
                'image/jpeg' => function_exists('imagejpeg') && @imagejpeg($target, null, 88),
                'image/png' => function_exists('imagepng') && @imagepng($target, null, 6),
                'image/webp' => function_exists('imagewebp') && @imagewebp($target, null, 85),
            };
            $data = ob_get_contents();
        }
        finally
        {
            ob_end_clean();
            imagedestroy($target);
        }
        if (!$written || !is_string($data) || $data === '')
        {
            return null;
        }
        if (strlen($data) <= 500000)
        {
            $this->cache->put($key, base64_encode($data), 86400);
        }
        return $data;
    }
}
