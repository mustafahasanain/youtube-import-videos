<?php
/**
 * Plugin Name: MikroTik YouTube Videos
 * Plugin URI: https://github.com/mustafahasanain/mikrotik-youtube-videos
 * Description: Displays YouTube videos on the MikroTik WooCommerce category page with custom styling
 * Version: 2.1.1
 * Author: Mustafa Hasanain
 * Author URI: https://mustafahasanain.com
 * License: GPL v2 or later
 * Text Domain: mikrotik-youtube
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

class MikroTik_YouTube_Videos {

    private $api_base_url = 'https://www.googleapis.com/youtube/v3/';

    /**
     * Constructor
     */
    public function __construct() {
        // Register shortcode
        add_shortcode('mikrotik_videos', array($this, 'render_videos'));

        // Enqueue styles and scripts
        add_action('wp_enqueue_scripts', array($this, 'enqueue_assets'));

        // Multiple sidebar hooks for theme compatibility
        add_action('woocommerce_sidebar', array($this, 'auto_display_in_sidebar'), 5);
        add_action('flatsome_sidebar', array($this, 'auto_display_in_sidebar'), 5);
        add_action('dynamic_sidebar_before', array($this, 'auto_display_in_sidebar'), 5);
        add_action('get_sidebar', array($this, 'auto_display_in_sidebar'), 5);

        // Widget registration
        add_action('widgets_init', array($this, 'register_widget'));

        // Admin menu for settings
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_init', array($this, 'register_settings'));

        // AJAX handler for manual refresh
        add_action('wp_ajax_mikrotik_refresh_videos', array($this, 'ajax_refresh_videos'));

        // Cron job for daily auto-update
        add_action('mikrotik_youtube_daily_sync', array($this, 'fetch_channel_videos'));

        // Activation/Deactivation hooks
        register_activation_hook(__FILE__, array($this, 'activate'));
        register_deactivation_hook(__FILE__, array($this, 'deactivate'));
    }

    /**
     * Plugin activation - Schedule cron job
     */
    public function activate() {
        if (!wp_next_scheduled('mikrotik_youtube_daily_sync')) {
            wp_schedule_event(time(), 'daily', 'mikrotik_youtube_daily_sync');
        }

        // Fetch videos immediately on activation
        $this->fetch_channel_videos();
    }

    /**
     * Plugin deactivation - Remove cron job
     */
    public function deactivate() {
        wp_clear_scheduled_hook('mikrotik_youtube_daily_sync');
    }

    /**
     * Enqueue CSS and JavaScript
     */
    public function enqueue_assets() {
        // Only load on MikroTik category or where shortcode is used
        if ($this->is_mikrotik_category() || $this->has_shortcode()) {
            wp_enqueue_style(
                'mikrotik-youtube-style',
                plugin_dir_url(__FILE__) . 'assets/style.css',
                array(),
                '2.1.1'
            );

            wp_enqueue_script(
                'mikrotik-youtube-script',
                plugin_dir_url(__FILE__) . 'assets/script.js',
                array('jquery'),
                '2.1.1',
                true
            );
        }
    }

    /**
     * Check if we're on the MikroTik category page
     */
    private function is_mikrotik_category() {
        if (!is_product_category()) {
            return false;
        }

        $current_category = get_queried_object();

        if (!$current_category) {
            return false;
        }

        // Check if category slug or name matches 'mikrotik' (case-insensitive)
        return (strtolower($current_category->slug) === 'mikrotik' ||
                strtolower($current_category->name) === 'mikrotik');
    }

    /**
     * Check if shortcode exists in current content
     */
    private function has_shortcode() {
        global $post;
        return is_a($post, 'WP_Post') && has_shortcode($post->post_content, 'mikrotik_videos');
    }

    /**
     * Auto-display videos in sidebar on MikroTik category page
     */
    public function auto_display_in_sidebar() {
        // Prevent duplicate display if already shown
        static $displayed = false;

        if ($displayed) {
            return;
        }

        if ($this->is_mikrotik_category()) {
            echo $this->render_videos(array('auto_inject' => true));
            $displayed = true;
        }
    }

    /**
     * Register custom widget
     */
    public function register_widget() {
        register_widget('MikroTik_YouTube_Widget');
    }

    /**
     * Extract channel ID from various YouTube URL formats
     */
    private function extract_channel_id($input) {
        // Already a channel ID (format: UC... or starts with UC)
        if (preg_match('/^UC[\w-]{22}$/', trim($input))) {
            return trim($input);
        }

        // Channel URL: youtube.com/channel/UC...
        if (preg_match('/youtube\.com\/channel\/(UC[\w-]{22})/', $input, $matches)) {
            return $matches[1];
        }

        // User URL: youtube.com/user/username
        if (preg_match('/youtube\.com\/user\/([\w-]+)/', $input, $matches)) {
            return $this->get_channel_id_from_username($matches[1]);
        }

        // Handle URL: youtube.com/@username
        if (preg_match('/youtube\.com\/@([\w-]+)/', $input, $matches)) {
            return $this->get_channel_id_from_handle($matches[1]);
        }

        // Handle without @: just the username/handle
        if (preg_match('/^@?([\w-]+)$/', trim($input), $matches)) {
            return $this->get_channel_id_from_handle($matches[1]);
        }

        // Custom URL: youtube.com/c/customname
        if (preg_match('/youtube\.com\/c\/([\w-]+)/', $input, $matches)) {
            return $this->get_channel_id_from_custom_url($matches[1]);
        }

        return false;
    }

    /**
     * Get channel ID from username using YouTube API
     */
    private function get_channel_id_from_username($username) {
        $api_key = get_option('mikrotik_youtube_api_key');
        if (empty($api_key)) {
            return false;
        }

        $url = add_query_arg(array(
            'part' => 'id',
            'forUsername' => $username,
            'key' => $api_key
        ), $this->api_base_url . 'channels');

        $response = wp_remote_get($url, array('timeout' => 15));

        if (is_wp_error($response)) {
            return false;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);

        if (isset($data['items'][0]['id'])) {
            return $data['items'][0]['id'];
        }

        return false;
    }

    /**
     * Get channel ID from handle (@username) using YouTube API
     */
    private function get_channel_id_from_handle($handle) {
        $api_key = get_option('mikrotik_youtube_api_key');
        if (empty($api_key)) {
            return false;
        }

        // Try search endpoint to find channel by handle
        $url = add_query_arg(array(
            'part' => 'id',
            'q' => $handle,
            'type' => 'channel',
            'maxResults' => 1,
            'key' => $api_key
        ), $this->api_base_url . 'search');

        $response = wp_remote_get($url, array('timeout' => 15));

        if (is_wp_error($response)) {
            return false;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);

        if (isset($data['items'][0]['id']['channelId'])) {
            return $data['items'][0]['id']['channelId'];
        }

        return false;
    }

    /**
     * Get channel ID from custom URL
     */
    private function get_channel_id_from_custom_url($custom_name) {
        // Custom URLs require search - same as handle
        return $this->get_channel_id_from_handle($custom_name);
    }

    /**
     * Fetch videos from YouTube channel
     */
    public function fetch_channel_videos() {
        $api_key = get_option('mikrotik_youtube_api_key');
        $channel_input = get_option('mikrotik_youtube_channel_id');
        $max_results = get_option('mikrotik_youtube_max_videos', 20);

        if (empty($api_key) || empty($channel_input)) {
            update_option('mikrotik_youtube_last_error', 'API Key or Channel ID not configured');
            return false;
        }

        // Extract channel ID from input (handles various formats)
        $channel_id = $this->extract_channel_id($channel_input);

        if (!$channel_id) {
            update_option('mikrotik_youtube_last_error', 'Invalid channel ID or URL format');
            return false;
        }

        // Build API request URL
        $url = add_query_arg(array(
            'part' => 'snippet',
            'channelId' => $channel_id,
            'maxResults' => intval($max_results),
            'order' => 'date',
            'type' => 'video',
            'key' => $api_key
        ), $this->api_base_url . 'search');

        // Make API request
        $response = wp_remote_get($url, array('timeout' => 30));

        if (is_wp_error($response)) {
            update_option('mikrotik_youtube_last_error', $response->get_error_message());
            return false;
        }

        $response_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        // Check for API errors
        if ($response_code !== 200) {
            $error_message = isset($data['error']['message']) ? $data['error']['message'] : 'API request failed';
            update_option('mikrotik_youtube_last_error', $error_message);
            return false;
        }

        // Parse videos
        $videos = array();

        if (isset($data['items']) && is_array($data['items'])) {
            foreach ($data['items'] as $item) {
                if (isset($item['id']['videoId'])) {
                    $video_id = $item['id']['videoId'];
                    $videos[] = array(
                        'title' => isset($item['snippet']['title']) ? $item['snippet']['title'] : 'Untitled Video',
                        'url' => 'https://www.youtube.com/watch?v=' . $video_id,
                        'video_id' => $video_id,
                        'published_at' => isset($item['snippet']['publishedAt']) ? $item['snippet']['publishedAt'] : '',
                        'description' => isset($item['snippet']['description']) ? $item['snippet']['description'] : ''
                    );
                }
            }
        }

        // Save videos to database
        update_option('mikrotik_youtube_videos', $videos);
        update_option('mikrotik_youtube_last_sync', current_time('mysql'));
        update_option('mikrotik_youtube_last_error', '');

        return count($videos);
    }

    /**
     * AJAX handler for manual video refresh
     */
    public function ajax_refresh_videos() {
        check_ajax_referer('mikrotik_youtube_refresh', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Unauthorized'));
        }

        $count = $this->fetch_channel_videos();

        if ($count === false) {
            $error = get_option('mikrotik_youtube_last_error', 'Unknown error');
            wp_send_json_error(array('message' => $error));
        } else {
            wp_send_json_success(array(
                'message' => sprintf('Successfully fetched %d videos', $count),
                'count' => $count,
                'last_sync' => get_option('mikrotik_youtube_last_sync')
            ));
        }
    }

    /**
     * Render the YouTube videos
     */
    public function render_videos($atts = array()) {
        // Check if we should only display on MikroTik category
        $only_mikrotik = get_option('mikrotik_youtube_only_category', true);

        // If not auto-injected and set to only MikroTik, check if we're on MikroTik page
        if (!isset($atts['auto_inject']) && $only_mikrotik) {
            if (!$this->is_mikrotik_category()) {
                return ''; // Don't display on non-MikroTik pages
            }
        }

        // Get saved videos from options
        $videos = get_option('mikrotik_youtube_videos', array());
        $initial_load = isset($atts['initial']) ? intval($atts['initial']) : 3;

        if (empty($videos) || !is_array($videos)) {
            // Only show message on MikroTik category or if explicitly used
            if ($this->is_mikrotik_category() || isset($atts['auto_inject'])) {
                return '<div class="mikrotik-youtube-container"><p>No videos found. Please configure the YouTube channel in settings.</p></div>';
            }
            return '';
        }

        ob_start();
        ?>
        <div class="mikrotik-youtube-container">
            <div class="mikrotik-youtube-header">
                <h3>YOUTUBE FEED (MIKROTIK)</h3>
            </div>
            <div class="mikrotik-youtube-videos">
                <?php
                $count = 0;
                foreach ($videos as $index => $video) :
                    $video_id = isset($video['video_id']) ? $video['video_id'] : $this->extract_video_id($video['url']);
                    if (!$video_id) continue;

                    // Use sddefault (640x480) which is more reliable than maxresdefault
                    $thumbnail = "https://img.youtube.com/vi/{$video_id}/sddefault.jpg";
                    $thumbnail_fallback = "https://img.youtube.com/vi/{$video_id}/hqdefault.jpg";
                    $display_class = ($count >= $initial_load) ? 'mikrotik-video-hidden' : '';
                    $count++;
                ?>
                <div class="mikrotik-video-item <?php echo esc_attr($display_class); ?>" data-video-index="<?php echo esc_attr($index); ?>">
                    <a href="<?php echo esc_url($video['url']); ?>" target="_blank" rel="noopener noreferrer">
                        <div class="mikrotik-video-thumbnail">
                            <img src="<?php echo esc_url($thumbnail); ?>"
                                 alt="<?php echo esc_attr($video['title']); ?>"
                                 onerror="this.onerror=null; this.src='<?php echo esc_url($thumbnail_fallback); ?>';">
                            <div class="mikrotik-play-overlay">
                                <svg class="mikrotik-play-icon" viewBox="0 0 68 48" xmlns="http://www.w3.org/2000/svg">
                                    <path d="M66.52,7.74c-0.78-2.93-2.49-5.41-5.42-6.19C55.79,.13,34,0,34,0S12.21,.13,6.9,1.55 C3.97,2.33,2.27,4.81,1.48,7.74C0.06,13.05,0,24,0,24s0.06,10.95,1.48,16.26c0.78,2.93,2.49,5.41,5.42,6.19 C12.21,47.87,34,48,34,48s21.79-0.13,27.1-1.55c2.93-0.78,4.64-3.26,5.42-6.19C67.94,34.95,68,24,68,24S67.94,13.05,66.52,7.74z" fill="#f00"></path>
                                    <path d="M 45,24 27,14 27,34" fill="#fff"></path>
                                </svg>
                            </div>
                        </div>
                    </a>
                </div>
                <?php endforeach; ?>
            </div>
            <?php if (count($videos) > $initial_load) : ?>
            <div class="mikrotik-load-more-container">
                <button class="mikrotik-load-more-btn" data-initial="<?php echo esc_attr($initial_load); ?>">
                    Load More...
                </button>
            </div>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Extract YouTube video ID from URL
     */
    private function extract_video_id($url) {
        $pattern = '/(?:youtube\.com\/(?:[^\/]+\/.+\/|(?:v|e(?:mbed)?)\/|.*[?&]v=)|youtu\.be\/)([^"&?\/ ]{11})/i';
        preg_match($pattern, $url, $matches);
        return isset($matches[1]) ? $matches[1] : false;
    }

    /**
     * Add admin menu
     */
    public function add_admin_menu() {
        add_menu_page(
            'MikroTik YouTube Videos',
            'MikroTik Videos',
            'manage_options',
            'mikrotik-youtube-videos',
            array($this, 'admin_page'),
            'dashicons-video-alt3',
            30
        );
    }

    /**
     * Register settings
     */
    public function register_settings() {
        register_setting('mikrotik_youtube_settings', 'mikrotik_youtube_api_key');
        register_setting('mikrotik_youtube_settings', 'mikrotik_youtube_channel_id');
        register_setting('mikrotik_youtube_settings', 'mikrotik_youtube_max_videos');
    }

    /**
     * Admin settings page
     */
    public function admin_page() {
        // Handle form submission
        if (isset($_POST['mikrotik_save_settings']) && check_admin_referer('mikrotik_youtube_save', 'mikrotik_youtube_nonce')) {
            $api_key = sanitize_text_field($_POST['api_key']);
            $channel_id = sanitize_text_field($_POST['channel_id']);
            $max_videos = intval($_POST['max_videos']);

            update_option('mikrotik_youtube_api_key', $api_key);
            update_option('mikrotik_youtube_channel_id', $channel_id);
            update_option('mikrotik_youtube_max_videos', $max_videos);

            // Fetch videos immediately after saving
            $count = $this->fetch_channel_videos();

            if ($count !== false) {
                echo '<div class="notice notice-success"><p>Settings saved! Fetched ' . $count . ' videos successfully.</p></div>';
            } else {
                $error = get_option('mikrotik_youtube_last_error', 'Unknown error');
                echo '<div class="notice notice-error"><p>Settings saved, but failed to fetch videos: ' . esc_html($error) . '</p></div>';
            }
        }

        // Get current settings
        $api_key = get_option('mikrotik_youtube_api_key', '');
        $channel_id = get_option('mikrotik_youtube_channel_id', '');
        $max_videos = get_option('mikrotik_youtube_max_videos', 20);
        $last_sync = get_option('mikrotik_youtube_last_sync', 'Never');
        $last_error = get_option('mikrotik_youtube_last_error', '');
        $videos = get_option('mikrotik_youtube_videos', array());
        $video_count = is_array($videos) ? count($videos) : 0;

        ?>
        <div class="wrap">
            <h1>MikroTik YouTube Videos Settings</h1>
            <p>Configure YouTube Data API to automatically fetch latest videos from your channel.</p>

            <?php if (!empty($last_error)) : ?>
            <div class="notice notice-error">
                <p><strong>Last Error:</strong> <?php echo esc_html($last_error); ?></p>
            </div>
            <?php endif; ?>

            <div class="card" style="max-width: 800px; margin-top: 20px;">
                <h2>Channel Configuration</h2>
                <form method="post" action="">
                    <?php wp_nonce_field('mikrotik_youtube_save', 'mikrotik_youtube_nonce'); ?>

                    <table class="form-table">
                        <tr>
                            <th scope="row">
                                <label for="api_key">YouTube API Key</label>
                            </th>
                            <td>
                                <input type="text" id="api_key" name="api_key" value="<?php echo esc_attr($api_key); ?>"
                                       class="regular-text" required>
                                <p class="description">
                                    Get your API key from <a href="https://console.cloud.google.com/apis/credentials" target="_blank">Google Cloud Console</a>.
                                    <a href="https://developers.google.com/youtube/v3/getting-started" target="_blank">Learn how</a>
                                </p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">
                                <label for="channel_id">YouTube Channel</label>
                            </th>
                            <td>
                                <input type="text" id="channel_id" name="channel_id" value="<?php echo esc_attr($channel_id); ?>"
                                       class="regular-text" required>
                                <p class="description">
                                    Enter channel URL, ID, or handle:<br>
                                    • Channel ID: <code>UCxxxxxxxxxxxxxxxx</code><br>
                                    • Channel URL: <code>https://youtube.com/channel/UCxxxxxxx</code><br>
                                    • Handle: <code>@username</code> or <code>https://youtube.com/@username</code>
                                </p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">
                                <label for="max_videos">Max Videos to Fetch</label>
                            </th>
                            <td>
                                <input type="number" id="max_videos" name="max_videos" value="<?php echo esc_attr($max_videos); ?>"
                                       min="5" max="50" class="small-text" required>
                                <p class="description">Number of latest videos to fetch (5-50). Default: 20</p>
                            </td>
                        </tr>
                    </table>

                    <p class="submit">
                        <input type="submit" name="mikrotik_save_settings" class="button button-primary" value="Save Settings & Fetch Videos">
                    </p>
                </form>
            </div>

            <div class="card" style="max-width: 800px; margin-top: 20px;">
                <h2>Status & Management</h2>
                <table class="form-table">
                    <tr>
                        <th scope="row">Last Sync</th>
                        <td><?php echo esc_html($last_sync); ?></td>
                    </tr>
                    <tr>
                        <th scope="row">Videos Cached</th>
                        <td><?php echo esc_html($video_count); ?> videos</td>
                    </tr>
                    <tr>
                        <th scope="row">Auto-Update</th>
                        <td>
                            <?php
                            $next_run = wp_next_scheduled('mikrotik_youtube_daily_sync');
                            if ($next_run) {
                                echo 'Next update: ' . date('Y-m-d H:i:s', $next_run);
                            } else {
                                echo 'Not scheduled';
                            }
                            ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Manual Refresh</th>
                        <td>
                            <button type="button" id="mikrotik-refresh-btn" class="button">
                                <span class="dashicons dashicons-update" style="vertical-align: middle;"></span>
                                Refresh Videos Now
                            </button>
                            <span id="mikrotik-refresh-status" style="margin-left: 10px;"></span>
                        </td>
                    </tr>
                </table>
            </div>

            <div class="card" style="max-width: 800px; margin-top: 20px;">
                <h2>Usage</h2>
                <p><strong>Automatic Display:</strong> Videos automatically appear in the sidebar on the MikroTik WooCommerce category page.</p>
                <p><strong>Shortcode:</strong> Use <code>[mikrotik_videos]</code> to display videos anywhere on your site.</p>
                <p><strong>Custom Initial Load:</strong> <code>[mikrotik_videos initial="5"]</code> - Shows 5 videos initially.</p>
            </div>

            <?php if ($video_count > 0) : ?>
            <div class="card" style="max-width: 800px; margin-top: 20px;">
                <h2>Current Videos (<?php echo $video_count; ?>)</h2>
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <th style="width: 60%;">Title</th>
                            <th style="width: 20%;">Published</th>
                            <th style="width: 20%;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach (array_slice($videos, 0, 10) as $video) : ?>
                        <tr>
                            <td><?php echo esc_html($video['title']); ?></td>
                            <td>
                                <?php
                                if (!empty($video['published_at'])) {
                                    echo date('Y-m-d', strtotime($video['published_at']));
                                }
                                ?>
                            </td>
                            <td>
                                <a href="<?php echo esc_url($video['url']); ?>" target="_blank" class="button button-small">View</a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php if ($video_count > 10) : ?>
                <p class="description">Showing first 10 of <?php echo $video_count; ?> videos.</p>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>

        <script>
        jQuery(document).ready(function($) {
            $('#mikrotik-refresh-btn').on('click', function() {
                var $btn = $(this);
                var $status = $('#mikrotik-refresh-status');

                $btn.prop('disabled', true);
                $status.html('<span style="color: #0073aa;">Fetching videos...</span>');

                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'mikrotik_refresh_videos',
                        nonce: '<?php echo wp_create_nonce('mikrotik_youtube_refresh'); ?>'
                    },
                    success: function(response) {
                        $btn.prop('disabled', false);
                        if (response.success) {
                            $status.html('<span style="color: #46b450;">✓ ' + response.data.message + '</span>');
                            setTimeout(function() {
                                location.reload();
                            }, 1500);
                        } else {
                            $status.html('<span style="color: #dc3232;">✗ ' + response.data.message + '</span>');
                        }
                    },
                    error: function() {
                        $btn.prop('disabled', false);
                        $status.html('<span style="color: #dc3232;">✗ Request failed</span>');
                    }
                });
            });
        });
        </script>

        <style>
        .card {
            background: #fff;
            border: 1px solid #ccd0d4;
            box-shadow: 0 1px 1px rgba(0,0,0,.04);
            padding: 20px;
            margin-bottom: 20px;
        }
        .card h2 {
            margin-top: 0;
            padding-bottom: 10px;
            border-bottom: 1px solid #eee;
        }
        </style>
        <?php
    }
}

/**
 * Custom Widget for MikroTik YouTube Videos
 */
class MikroTik_YouTube_Widget extends WP_Widget {

    public function __construct() {
        parent::__construct(
            'mikrotik_youtube_widget',
            'MikroTik YouTube Videos',
            array('description' => 'Displays YouTube videos from your channel (only on MikroTik category page)')
        );
    }

    /**
     * Widget frontend display
     */
    public function widget($args, $instance) {
        // Only display on MikroTik category page
        if (!is_product_category()) {
            return;
        }

        $current_category = get_queried_object();
        if (!$current_category) {
            return;
        }

        // Check if this is the MikroTik category
        $is_mikrotik = (strtolower($current_category->slug) === 'mikrotik' ||
                       strtolower($current_category->name) === 'mikrotik');

        if (!$is_mikrotik) {
            return;
        }

        echo $args['before_widget'];

        // Render videos using global instance
        global $mikrotik_youtube_plugin;
        if ($mikrotik_youtube_plugin) {
            echo $mikrotik_youtube_plugin->render_videos(array('auto_inject' => true));
        }

        echo $args['after_widget'];
    }

    /**
     * Widget backend form
     */
    public function form($instance) {
        ?>
        <p>
            <strong>MikroTik YouTube Videos Widget</strong>
        </p>
        <p>
            This widget automatically displays YouTube videos on the MikroTik WooCommerce category page only.
        </p>
        <p>
            No configuration needed - just drag this widget to your sidebar!
        </p>
        <p style="background: #e7f7ff; padding: 10px; border-left: 3px solid #00a0d2;">
            <strong>Note:</strong> Videos are configured in <a href="<?php echo admin_url('admin.php?page=mikrotik-youtube-videos'); ?>">MikroTik Videos settings</a>.
        </p>
        <?php
    }

    /**
     * Widget update
     */
    public function update($new_instance, $old_instance) {
        return array();
    }
}

// Initialize the plugin
global $mikrotik_youtube_plugin;
$mikrotik_youtube_plugin = new MikroTik_YouTube_Videos();
