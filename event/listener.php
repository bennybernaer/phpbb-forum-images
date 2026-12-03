<?php
/**
 * Forum Images. An extension for the phpBB Forum Software package.
 *
 * @copyright (c) 2026 bennybernaer
 * @license GNU General Public License, version 2 (GPL-2.0)
 */

namespace bennybernaer\forumimages\event;

use bennybernaer\forumimages\service\image_access;
use phpbb\config\config;
use phpbb\controller\helper as controller_helper;
use phpbb\db\driver\driver_interface;
use phpbb\template\template;
use phpbb\user;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class listener implements EventSubscriberInterface
{
    public function __construct(
        protected config $config,
        protected driver_interface $db,
        protected template $template,
        protected controller_helper $controller_helper,
        protected user $user,
        protected string $phpbb_root_path,
        protected string $php_ext,
        protected image_access $access
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'core.viewforum_get_topic_data' => 'load_images',
        ];
    }

    public function load_images($event): void
    {
        $current_forum_id = (int) $event['forum_id'];
        $target_forum_id = (int) ($this->config['forumimages_forum_id'] ?? 0);

        if ($target_forum_id <= 0 || $current_forum_id !== $target_forum_id)
        {
            return;
        }

        if (!$this->access->can_read_forum($target_forum_id, (string) $event['forum_data']['forum_password'])
            || !$this->access->can_view_images())
        {
            return;
        }

        $limit = max(1, min(40, (int) ($this->config['forumimages_count'] ?? 9)));
        $minimum = max(1, min($limit, (int) ($this->config['forumimages_min_count'] ?? 1)));
        $size = max(30, min(200, (int) ($this->config['forumimages_size'] ?? 120)));
        $source = max(0, min(2, (int) ($this->config['forumimages_source'] ?? 2)));
        $carousel = (bool) ($this->config['forumimages_carousel'] ?? 1);
        $excluded_topics = $this->access->excluded_topics();
        $candidates = [];

        if (($source === 1 || $source === 2) && $this->access->can_download($target_forum_id))
        {
            $this->collect_attachment_images($target_forum_id, $limit * 4, $candidates, $excluded_topics);
        }

        if ($source === 0 || $source === 2)
        {
            $this->collect_post_images($target_forum_id, $limit * 4, $candidates, $excluded_topics);
        }

        if (!$candidates)
        {
            return;
        }

        usort($candidates, static fn (array $a, array $b): int => $b['time'] <=> $a['time']);

        $seen = [];
        $images = [];

        foreach ($candidates as $candidate)
        {
            $key = $candidate['image'];

            if (isset($seen[$key]))
            {
                continue;
            }

            $seen[$key] = true;
            $images[] = $candidate;

            if (count($images) >= $limit)
            {
                break;
            }
        }

        if (count($images) < $minimum)
        {
            return;
        }

        $this->user->add_lang_ext('bennybernaer/forumimages', 'common');

        foreach ($images as $image)
        {
            $this->template->assign_block_vars('forumimages', [
                'IMAGE_URL' => $image['image'],
                'POST_URL'  => $image['post'],
                'ALT'       => $image['alt'],
            ]);
        }

        $this->template->assign_vars([
            'FORUMIMAGES_DISPLAY'  => true,
            'FORUMIMAGES_SIZE'     => $size,
            'FORUMIMAGES_CAROUSEL' => $carousel,
        ]);
    }

    protected function collect_attachment_images(int $forum_id, int $limit, array &$candidates, array $excluded_topics): void
    {
        $sql = 'SELECT a.attach_id, a.real_filename, a.mimetype, a.extension, a.filetime, a.post_msg_id, a.in_message, a.is_orphan, a.topic_id AS attachment_topic_id,
                    p.post_id, p.forum_id, p.topic_id, p.post_subject, p.post_visibility,
                    t.topic_poster, t.topic_type, t.topic_visibility, t.topic_moved_id, f.forum_password
                FROM ' . ATTACHMENTS_TABLE . ' a
                INNER JOIN ' . POSTS_TABLE . ' p ON p.post_id = a.post_msg_id AND p.topic_id = a.topic_id
                INNER JOIN ' . TOPICS_TABLE . ' t ON t.topic_id = p.topic_id AND t.forum_id = p.forum_id
                INNER JOIN ' . FORUMS_TABLE . ' f ON f.forum_id = p.forum_id
                WHERE p.forum_id = ' . $forum_id . '
                    AND p.post_visibility = ' . ITEM_APPROVED . '
                    AND t.topic_visibility = ' . ITEM_APPROVED . '
                    AND t.topic_moved_id = 0
                    ' . ($excluded_topics ? 'AND ' . $this->db->sql_in_set('p.topic_id', $excluded_topics, true) : '') . '
                    AND a.in_message = 0
                    AND a.is_orphan = 0
                    AND a.mimetype ' . $this->db->sql_like_expression('image/' . $this->db->get_any_char()) . '
                ORDER BY a.filetime DESC';

        $result = $this->db->sql_query_limit($sql, $limit);

        while ($row = $this->db->sql_fetchrow($result))
        {
            if (!$this->access->can_view_attachment($row))
            {
                continue;
            }

            $filename = (string) $row['real_filename'];
            $subject = (string) $row['post_subject'];

            $image_url = $this->controller_helper->route('bennybernaer_forumimages_image', [
                'id' => (int) $row['attach_id'],
            ]);

            $candidates[] = [
                'image' => $image_url,
                'post' => append_sid("{$this->phpbb_root_path}viewtopic.{$this->php_ext}", 'p=' . (int) $row['post_msg_id']) . '#p' . (int) $row['post_msg_id'],
                'alt' => $this->escape($filename !== '' ? $filename : $subject),
                'time' => (int) $row['filetime'],
            ];
        }

        $this->db->sql_freeresult($result);
    }

    protected function collect_post_images(int $forum_id, int $limit, array &$candidates, array $excluded_topics): void
    {
        $img_markup = $this->db->sql_like_expression($this->db->get_any_char() . '<IMG' . $this->db->get_any_char());
        $legacy_img = $this->db->sql_like_expression($this->db->get_any_char() . '[img' . $this->db->get_any_char());

        $sql = 'SELECT p.post_id, p.forum_id, p.topic_id, p.post_subject, p.post_text, p.post_time, p.post_visibility,
                    t.topic_poster, t.topic_type, t.topic_visibility, t.topic_moved_id, f.forum_password
                FROM ' . POSTS_TABLE . ' p
                INNER JOIN ' . TOPICS_TABLE . ' t ON t.topic_id = p.topic_id AND t.forum_id = p.forum_id
                INNER JOIN ' . FORUMS_TABLE . ' f ON f.forum_id = p.forum_id
                WHERE p.forum_id = ' . $forum_id . '
                    AND p.post_visibility = ' . ITEM_APPROVED . '
                    AND t.topic_visibility = ' . ITEM_APPROVED . '
                    AND t.topic_moved_id = 0
                    ' . ($excluded_topics ? 'AND ' . $this->db->sql_in_set('p.topic_id', $excluded_topics, true) : '') . '
                    AND (p.post_text ' . $img_markup . ' OR p.post_text ' . $legacy_img . ')
                ORDER BY p.post_time DESC';

        $result = $this->db->sql_query_limit($sql, $limit);

        while ($row = $this->db->sql_fetchrow($result))
        {
            if (!$this->access->can_read_topic($row))
            {
                continue;
            }

            $post_text = (string) $row['post_text'];
            $urls = $this->extract_image_urls($post_text);

            foreach ($urls as $url)
            {
                $candidates[] = [
                    'image' => $this->escape($url),
                    'post' => append_sid("{$this->phpbb_root_path}viewtopic.{$this->php_ext}", 'p=' . (int) $row['post_id']) . '#p' . (int) $row['post_id'],
                    'alt' => $this->escape((string) $row['post_subject']),
                    'time' => (int) $row['post_time'],
                ];
            }
        }

        $this->db->sql_freeresult($result);
    }

    protected function extract_image_urls(string $post_text): array
    {
        $urls = [];

        // phpBB 4 / s9e TextFormatter stores [img] as <IMG src="..."> markup.
        if (preg_match_all('#<IMG\\b[^>]*\\bsrc="([^"]+)"[^>]*>#i', $post_text, $matches))
        {
            foreach ($matches[1] as $raw_url)
            {
                $url = html_entity_decode((string) $raw_url, ENT_QUOTES | ENT_HTML5, 'UTF-8');

                if ($this->is_http_url($url))
                {
                    $urls[] = $url;
                }
            }
        }

        // Fallback for legacy/unreparsed posts that may still contain literal BBCode.
        if (preg_match_all('#\\[img(?::[a-z0-9]+)?\\](.*?)\\[/img(?::[a-z0-9]+)?\\]#is', $post_text, $legacy_matches))
        {
            foreach ($legacy_matches[1] as $raw_url)
            {
                $url = html_entity_decode(trim((string) $raw_url), ENT_QUOTES | ENT_HTML5, 'UTF-8');

                if ($this->is_http_url($url))
                {
                    $urls[] = $url;
                }
            }
        }

        return array_values(array_unique($urls));
    }

    protected function is_http_url(string $url): bool
    {
        if (!filter_var($url, FILTER_VALIDATE_URL))
        {
            return false;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        return $scheme === 'http' || $scheme === 'https';
    }

    protected function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
