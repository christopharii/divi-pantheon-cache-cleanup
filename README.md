# Divi Cache Cleanup for Pantheon

A dashboard snippet for checking and removing empty Divi CSS cache directories on Pantheon. The cleanup keeps generated CSS files and the cache symlink in place. It is intended for sites where empty directories build up after a Divi CSS purge and slow down later saves.

## Requirements

- WordPress with Divi active on Pantheon. The snippet supports the cache layouts used by Divi 4.27.9 and Divi 5.20.0.
- Divi uses the writable `/files/et-cache` directory through either a direct `wp-content/et-cache` symlink or Pantheon’s `wp-content/uploads` symlink to `/files` with `et-cache` inside it.
- A WordPress administrator account and the Code Snippets plugin for the installation steps below.

## Install and test

1. Start in Pantheon Dev. In WordPress, go to **Snippets → Add New** and create a PHP snippet called **Divi Cache Cleanup**.
2. Copy [`divi-cache-cleanup-snippet.php`](divi-cache-cleanup-snippet.php) into the editor without the opening `<?php` line. Select **Only run in administration area**, then save and activate the snippet. Keep a single copy if the site already has this cleanup tool.
3. Open **Tools → Divi Cache Cleanup**. Confirm the displayed environment, then choose **Check for empty folders**. To prune, choose **Remove empty folders**. Keep the page open while it works through the cache in batches.
4. Run **Check for empty folders** again to verify the result. To remove the tool from the menu, deactivate the snippet in Code Snippets.

## What the actions do

**Check** counts empty subdirectories. **Remove** deletes only verified-empty subdirectories, including parents that become empty during cleanup. The snippet limits the scan to the expected Divi cache path, skips symlinks inside it, and uses PHP’s `rmdir()` for removal. Access is restricted to users with `manage_options`.

The tool runs when an administrator clicks a button. Divi’s **Clear CSS Cache** remains the separate option for deleting generated CSS and forcing regeneration.

[Pantheon’s Divi guidance](https://docs.pantheon.io/wordpress-known-issues#divi-wordpress-theme--visual-page-builder) · [Pantheon’s symlink guidance](https://docs.pantheon.io/symlinks-assumed-write-access)
