<?php
/**
 * Plugin Name: Animated WebP Upload Fix
 * Description: Lets animated WebP upload without generating subsizes (which often fails). Forces GD first, allows .webp.
 * Version: 1.0.1
 * Update URI: https://github.com/stronganchor/animated-webp-upload-fix
 * Author: Strong Anchor Tech
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function awof_get_update_branch() {
    $branch = 'main';

    if ( defined( 'AWOF_UPDATE_BRANCH' ) && is_string( AWOF_UPDATE_BRANCH ) ) {
        $override = trim( AWOF_UPDATE_BRANCH );
        if ( '' !== $override ) {
            $branch = $override;
        }
    }

    return (string) apply_filters( 'awof_update_branch', $branch );
}

function awof_bootstrap_update_checker() {
    $checker_file = plugin_dir_path( __FILE__ ) . 'plugin-update-checker/plugin-update-checker.php';
    if ( ! file_exists( $checker_file ) ) {
        return;
    }

    require_once $checker_file;

    if ( ! class_exists( '\YahnisElsts\PluginUpdateChecker\v5\PucFactory' ) ) {
        return;
    }

    $repo_url = (string) apply_filters( 'awof_update_repository', 'https://github.com/stronganchor/animated-webp-upload-fix' );
    $slug     = dirname( plugin_basename( __FILE__ ) );

    $update_checker = \YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
        $repo_url,
        __FILE__,
        $slug
    );

    $update_checker->setBranch( awof_get_update_branch() );

    foreach ( array( 'AWOF_GITHUB_TOKEN', 'STRONGANCHOR_GITHUB_TOKEN', 'ANCHOR_GITHUB_TOKEN' ) as $constant_name ) {
        if ( ! defined( $constant_name ) || ! is_string( constant( $constant_name ) ) ) {
            continue;
        }

        $token = trim( (string) constant( $constant_name ) );
        if ( '' !== $token ) {
            $update_checker->setAuthentication( $token );
            break;
        }
    }
}

awof_bootstrap_update_checker();

// 1) Make sure .webp is allowed.
add_filter('upload_mimes', function ($m) {
    $m['webp'] = 'image/webp';
    return $m;
});

// 2) Prefer GD over Imagick (many hosts’ Imagick builds struggle with animated webp).
add_filter('wp_image_editors', function ($editors) {
    return array('WP_Image_Editor_GD', 'WP_Image_Editor_Imagick');
});

/**
 * Detect if a WebP file is animated.
 * Strategy:
 *  - If VP8X chunk present, check animation flag (bit 1).
 *  - Also look for ANIM/ANMF chunks as a fallback.
 */
function awof_is_animated_webp($file) {
    if (!is_readable($file)) return false;

    $fh = @fopen($file, 'rb');
    if (!$fh) return false;
    // Read up to 64KB—enough to catch headers and ANIM/ANMF chunks.
    $data = @fread($fh, 65536);
    @fclose($fh);
    if ($data === false) return false;

    // Quick sanity: RIFF .... WEBP
    if (strpos($data, 'WEBP') === false) return false;

    // Look for VP8X chunk (extended header)
    $vp8xPos = strpos($data, 'VP8X');
    if ($vp8xPos !== false) {
        // VP8X layout: 'VP8X'(4) + chunkSize(4) + flags(1) + 3 reserved + canvas size(6)
        $flagsOffset = $vp8xPos + 8;
        if (isset($data[$flagsOffset])) {
            $flags = ord($data[$flagsOffset]);
            // Bit 1 (0x02) = Animation present
            if ($flags & 0x02) {
                return true;
            }
        }
    }

    // Fallback: look for animation chunks
    if (strpos($data, 'ANIM') !== false || strpos($data, 'ANMF') !== false) {
        return true;
    }

    return false;
}

/**
 * 3) Skip generating subsizes for animated WebP (this is what usually fails).
 *    Returning an empty array tells WP: "don't make thumbnails for this one".
 */
function awof_skip_subsizes_for_animated_webp($sizes, $metadata = null, $attachment_id = 0) {
    if (!$attachment_id) return $sizes;

    $mime = get_post_mime_type($attachment_id);
    if ($mime !== 'image/webp') return $sizes;

    $file = get_attached_file($attachment_id);
    if (!$file) return $sizes;

    if (awof_is_animated_webp($file)) {
        // Also disable the “big image” downscale for this file.
        add_filter('big_image_size_threshold', '__return_false', 99);
        return array(); // <- no subsizes = no processing = no crash
    }

    return $sizes;
}
add_filter('intermediate_image_sizes_advanced', 'awof_skip_subsizes_for_animated_webp', 10, 3);
