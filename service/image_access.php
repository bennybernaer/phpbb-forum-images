<?php
/**
 * Forum Images. An extension for the phpBB Forum Software package.
 * @copyright (c) 2026 bennybernaer
 * @license GNU General Public License, version 2 (GPL-2.0)
 */

namespace bennybernaer\forumimages\service;

use phpbb\auth\auth;
use phpbb\cache\service as cache_service;
use phpbb\config\config;
use phpbb\db\driver\driver_interface;
use phpbb\extension\manager;
use phpbb\user;

class image_access
{
    private array $forum_access = [];
    private array $attachment_extensions = [];

    public function __construct(
        private config $config,
        private auth $auth,
        private driver_interface $db,
        private user $user,
        private cache_service $cache,
        private manager $extension_manager,
        private ?object $read_others = null
    ) {
    }

    public function can_read_forum(int $forum_id, string $password): bool
    {
        if ($forum_id <= 0 || $forum_id !== (int) ($this->config['forumimages_forum_id'] ?? 0)
            || !$this->auth->acl_get('f_list', $forum_id) || !$this->auth->acl_get('f_read', $forum_id))
        {
            return false;
        }

        if ($password === '')
        {
            return true;
        }

        if (empty($this->user->session_id))
        {
            return false;
        }

        if (!array_key_exists($forum_id, $this->forum_access))
        {
            $sql = 'SELECT forum_id FROM ' . FORUMS_ACCESS_TABLE . '
                WHERE forum_id = ' . $forum_id . '
                    AND user_id = ' . (int) $this->user->data['user_id'] . "
                    AND session_id = '" . $this->db->sql_escape($this->user->session_id) . "'";
            $result = $this->db->sql_query_limit($sql, 1);
            $this->forum_access[$forum_id] = (bool) $this->db->sql_fetchrow($result);
            $this->db->sql_freeresult($result);
        }

        return $this->forum_access[$forum_id];
    }

    public function can_read_topic(array $row): bool
    {
        $forum_id = (int) $row['forum_id'];
        if (!$this->can_read_forum($forum_id, (string) $row['forum_password'])
            || (int) $row['post_visibility'] !== ITEM_APPROVED
            || (int) $row['topic_visibility'] !== ITEM_APPROVED
            || (int) $row['topic_moved_id'] !== 0
            || in_array((int) $row['topic_id'], $this->excluded_topics(), true))
        {
            return false;
        }

        if (!$this->extension_manager->is_enabled('bennybernaer/readotherstopics'))
        {
            return true;
        }

        // If enabled but unavailable, fail closed instead of exposing restricted images.
        if ($this->read_others === null || !is_callable([$this->read_others, 'permission_evaluate']))
        {
            return false;
        }

        return $this->read_others->permission_evaluate([
            'forum_id' => $forum_id,
            'topic_id' => (int) $row['topic_id'],
            'post_id' => (int) $row['post_id'],
            'topic_poster' => (int) $row['topic_poster'],
            'topic_type' => (int) $row['topic_type'],
        ]) === 'FULL_READ';
    }

    public function can_view_images(): bool
    {
        return (bool) $this->user->optionget('viewimg');
    }

    public function can_download(int $forum_id): bool
    {
        return !empty($this->config['allow_attachments'])
            && !empty($this->config['img_display_inlined'])
            && $this->can_view_images()
            && $this->auth->acl_get('u_download')
            && $this->auth->acl_get('f_download', $forum_id);
    }

    public function can_view_attachment(array $row): bool
    {
        $forum_id = (int) $row['forum_id'];
        if (!in_array((int) ($this->config['forumimages_source'] ?? 2), [1, 2], true)
            || !$this->can_read_topic($row) || !$this->can_download($forum_id)
            || (int) $row['in_message'] !== 0 || (int) $row['is_orphan'] !== 0
            || (int) $row['attachment_topic_id'] !== (int) $row['topic_id']
            || self::raster_mime((string) $row['mimetype']) === '')
        {
            return false;
        }

        // Same extension-group permission data that phpBB uses for attachments.
        if (!isset($this->attachment_extensions[$forum_id]))
        {
            $this->attachment_extensions[$forum_id] = $this->cache->obtain_attach_extensions($forum_id);
        }
        $extensions = $this->attachment_extensions[$forum_id];
        $extension = (string) $row['extension'];
        return isset($extensions['_allowed_'][$extension], $extensions[$extension]['display_cat'])
            && (int) $extensions[$extension]['display_cat'] === \phpbb\attachment\attachment_category::IMAGE;
    }

    public function excluded_topics(): array
    {
        $ids = preg_split('/[\s,;]+/', (string) ($this->config['forumimages_exclude_topics'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
    }

    public static function raster_mime(string $mime): string
    {
        return match (strtolower($mime)) {
            'image/jpeg', 'image/jpg', 'image/pjpeg' => 'image/jpeg',
            'image/png' => 'image/png',
            'image/gif' => 'image/gif',
            'image/webp' => 'image/webp',
            'image/avif' => 'image/avif',
            'image/bmp', 'image/x-ms-bmp' => 'image/bmp',
            default => '',
        };
    }
}
