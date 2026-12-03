# Forum Images

phpBB 4.0 extension by **bennybernaer**.

Displays recent images from one selected forum above the forum title. Supports phpBB 4 TextFormatter `[img]` images and image attachments, an optional continuous carousel, configurable image count, minimum count, thumbnail size, and excluded topic IDs.

## Features

- Select one target forum from the ACP
- Use `[img]` images, image attachments, or both
- Continuous carousel or static row
- Font Awesome previous/next controls using phpBB 4's `Icon()` helper (25 × 25 px in Evolution)
- Smooth manual navigation one image at a time while automatic scrolling continues
- Permission-checked attachment images with thumbnails cached through phpBB
- Configurable maximum/minimum image count
- Configurable thumbnail size
- Exclude specific topic IDs
- Respects existing phpBB forum permissions and content visibility
- Separate prosilver/default and Evolution styling
- English and Dutch language files

## Requirements

- phpBB 4.0.x
- PHP 8.2 or newer

## Installation

1. Download `downloads/forumimages-1.0.3.zip` or the latest GitHub Release.
2. Extract it so the extension is located at `ext/bennybernaer/forumimages/`.
3. Go to **ACP > Customise > Manage extensions**.
4. Enable **Forum Images**.
5. Open the extension settings and select the target forum.

### Upgrading from 1.0.2 or earlier

1. Disable Forum Images in the ACP (do not delete its data).
2. Back up the extension if required. Remove the old generated image files in `ext/bennybernaer/forumimages/thumbs/` or replace the entire extension directory with the new package. Do not remove the original phpBB attachment storage directory.
3. Upload the complete new package, including the hidden `thumbs/.htaccess` file. On Nginx or another server that does not honour `.htaccess`, explicitly deny HTTP access to the legacy `thumbs/` directory. Confirm that any previously saved thumbnail URL returns 403 or 404 in a fresh browser session.
4. Enable Forum Images and purge the phpBB cache if needed. The existing ACP settings are retained. The extension also attempts to remove legacy generated thumbnails when enabled; verify that no old image files remain, especially if file permissions prevent automatic removal.

Attachment images now use a dedicated read-only controller. It checks current forum, topic and attachment permissions before accessing the image or its cached thumbnail. Resized JPEG, PNG and WebP thumbnails are stored through phpBB's existing cache driver with a 24-hour expiry, rather than in a publicly accessible image directory. Originals remain unmodified. Small images, animated GIFs and images that cannot be resized safely use the original through the same protected controller. Remote storage and the optional phpBB secure-download policy are delegated to phpBB's attachment controller after the additional Forum Images permission checks. The standard phpBB cache directory must remain protected from direct HTTP access.

The original external `[img]` URLs are not copied or proxied; their hosting server continues to control access to those images.

## Default settings

No forum selected, both image sources, carousel enabled, 9 images, minimum 1 image, 120 px thumbnails.

## Permissions

The extension adds no custom permissions. It requires forum listing and reading permissions, honours session-specific password access, and integrates with Read Others' Topics when enabled. Only approved, non-moved topics and approved posts from the configured forum are used. Excluded topics, private-message attachments and orphaned attachments are not displayed. Attachment images additionally require user and forum download permissions, the relevant image-display settings and an allowed image extension group. A saved Forum Images attachment URL is checked again on every request. Image responses are marked private and no-store.

See `CHANGELOG.md` for release details.

## License

GPL-2.0-only
