<?php
/**
 * Use the classic editor instead of the block editor.
 * Replaces the Classic Editor plugin.
 */
add_filter('use_block_editor_for_post', '__return_false', 100);
add_filter('use_block_editor_for_post_type', '__return_false', 100);
