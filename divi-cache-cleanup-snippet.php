<?php
/**
 * Code Snippets PHP snippet. Paste without the opening PHP tag.
 * Run only in administration area.
 */

final class DPC_Divi_Cache_Cleanup {
    private const ROOT = '/files/et-cache';
    private const ACTION = 'dpc_divi_cache_cleanup';
    private const CAPABILITY = 'manage_options';

    public static function register_page() {
        if ( ! defined( 'PANTHEON_ENVIRONMENT' ) ) {
            return;
        }

        $hook = add_management_page(
            'Divi Cache Cleanup',
            'Divi Cache Cleanup',
            self::CAPABILITY,
            'dpc-divi-cache-cleanup',
            array( self::class, 'render_page' )
        );

        if ( $hook ) {
            add_action( "admin_print_footer_scripts-{$hook}", array( self::class, 'print_script' ) );
        }
    }

    public static function render_page() {
        if ( ! current_user_can( self::CAPABILITY ) ) {
            return;
        }
        ?>
        <div class="wrap" id="dpc-divi-cache-cleanup"
             data-endpoint="<?php echo esc_url( admin_url( 'admin-ajax.php', 'relative' ) ); ?>"
             data-action="<?php echo esc_attr( self::ACTION ); ?>"
             data-nonce="<?php echo esc_attr( wp_create_nonce( self::ACTION ) ); ?>">
            <h1>Divi Cache Cleanup</h1>
            <p>Environment: <strong><?php echo esc_html( ucfirst( PANTHEON_ENVIRONMENT ) ); ?></strong></p>
            <p>Check or remove empty Divi cache folders. Cleanup preserves CSS files and the cache symlink.</p>
            <p>
                <button type="button" class="button" data-mode="report">Check for empty folders</button>
                <button type="button" class="button button-primary" data-mode="apply">Remove empty folders</button>
            </p>
            <p role="status" aria-atomic="true" data-result></p>
        </div>
        <?php
    }

    public static function print_script() {
        wp_print_inline_script_tag( <<<'JS'
(() => {
    const page = document.getElementById('dpc-divi-cache-cleanup');
    if (!page) return;

    const buttons = Array.from(page.querySelectorAll('[data-mode]'));
    const result = page.querySelector('[data-result]');
    const folders = (count) => count === 1 ? 'folder' : 'folders';

    async function run(mode) {
        buttons.forEach((button) => { button.disabled = true; });
        result.textContent = mode === 'apply' ? 'Removing empty folders…' : 'Checking folders…';

        let job = '';
        try {
            for (;;) {
                const response = await fetch(page.dataset.endpoint, {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: new URLSearchParams({
                        action: page.dataset.action,
                        nonce: page.dataset.nonce,
                        mode,
                        job,
                    }),
                });
                const reply = await response.json();
                if (!response.ok || !reply.success) {
                    throw new Error(reply.data?.message || 'The cache request failed.');
                }

                const { checked, empty, removed, skipped } = reply.data;
                if (reply.data.complete) {
                    result.textContent = mode === 'apply'
                        ? `Removed ${removed} empty ${folders(removed)}. Checked ${checked} ${folders(checked)}.`
                        : `Found ${empty} empty ${folders(empty)} out of ${checked} checked.`;
                    if (skipped) {
                        result.textContent += ` Could not check or remove ${skipped} ${folders(skipped)}.`;
                    }
                    return;
                }

                result.textContent = `Checked ${checked} ${folders(checked)} so far…`;
                job = reply.data.job;
            }
        } catch (error) {
            result.textContent = `${error.message} Run Check for empty folders to see the current count.`;
        } finally {
            buttons.forEach((button) => { button.disabled = false; });
        }
    }

    buttons.forEach((button) => {
        button.addEventListener('click', () => run(button.dataset.mode));
    });
})();
JS
        );
    }

    public static function handle_request() {
        if (
            'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' )
            || ! current_user_can( self::CAPABILITY )
            || ! check_ajax_referer( self::ACTION, 'nonce', false )
        ) {
            wp_send_json_error( array( 'message' => 'Reload the Tools page and try again.' ), 403 );
        }

        if ( ! self::has_writable_cache() ) {
            wp_send_json_error( array( 'message' => 'The expected writable Divi cache could not be verified.' ), 409 );
        }

        $job = $_POST['job'] ?? '';
        if ( ! is_string( $job ) || ( '' !== $job && ! wp_is_uuid( $job, 4 ) ) ) {
            wp_send_json_error( array( 'message' => 'The cleanup request is invalid.' ), 400 );
        }

        if ( '' === $job ) {
            $mode = $_POST['mode'] ?? '';
            if ( ! in_array( $mode, array( 'report', 'apply' ), true ) ) {
                wp_send_json_error( array( 'message' => 'Choose a cache cleanup action.' ), 400 );
            }
            $job = wp_generate_uuid4();
            $state = array(
                'apply' => 'apply' === $mode,
                'pending' => array( array( self::ROOT, false ) ),
                'checked' => 0,
                'empty' => 0,
                'removed' => 0,
                'skipped' => 0,
            );
        } else {
            $state = get_transient( self::job_key( $job ) );
            if ( false === $state ) {
                wp_send_json_error( array( 'message' => 'The scan expired. Start a new check or cleanup.' ), 410 );
            }
        }

        $state = self::scan_batch( $state, self::ROOT );
        $complete = empty( $state['pending'] );
        $key = self::job_key( $job );

        if ( $complete ) {
            delete_transient( $key );
        } elseif ( ! set_transient( $key, $state, 10 * MINUTE_IN_SECONDS ) ) {
            wp_send_json_error( array( 'message' => 'Could not save the scan progress.' ), 500 );
        }

        wp_send_json_success( array(
            'job' => $job,
            'complete' => $complete,
            'checked' => $state['checked'],
            'empty' => $state['empty'],
            'removed' => $state['removed'],
            'skipped' => $state['skipped'],
        ) );
    }

    private static function has_writable_cache() {
        if (
            ! defined( 'PANTHEON_ENVIRONMENT' )
            || ! is_callable( array( 'ET_Core_PageResource', 'get_cache_directory' ) )
        ) {
            return false;
        }

        $cache = ET_Core_PageResource::get_cache_directory();
        $direct_link = WP_CONTENT_DIR . '/et-cache';
        $uploads_link = WP_CONTENT_DIR . '/uploads';

        $known_path = ( $cache === $direct_link && is_link( $direct_link ) )
            || ( $cache === $uploads_link . '/et-cache'
                && is_link( $uploads_link )
                && realpath( $uploads_link ) === dirname( self::ROOT )
                && ! is_link( $cache ) );

        return $known_path
            && realpath( $cache ) === self::ROOT
            && ! is_link( self::ROOT )
            && is_dir( self::ROOT )
            && is_writable( self::ROOT );
    }

    private static function job_key( $job ) {
        return self::ACTION . '_' . get_current_user_id() . '_' . $job;
    }

    private static function scan_batch( $state, $root ) {
        $deadline = microtime( true ) + 1.5;
        for ( $i = 0; $state['pending'] && $i < 50 && ( 0 === $i || microtime( true ) < $deadline ); ++$i ) {
            list( $path, $recheck ) = array_pop( $state['pending'] );
            clearstatcache( true, $path );
            if ( is_link( $path ) || ! is_dir( $path ) || realpath( $path ) !== $path ) {
                continue;
            }

            $entries = @scandir( $path, SCANDIR_SORT_NONE );
            if ( false === $entries ) {
                ++$state['skipped'];
                continue;
            }

            if ( ! $recheck && $root !== $path ) {
                ++$state['checked'];
            }

            $children = array_diff( $entries, array( '.', '..' ) );
            if ( ! $children && $root !== $path ) {
                ++$state['empty'];
                if ( $state['apply'] ) {
                    // rmdir refuses a directory that has gained a file since the scan.
                    if ( @rmdir( $path ) ) {
                        ++$state['removed'];
                    } else {
                        ++$state['skipped'];
                    }
                }
                continue;
            }

            if ( $recheck ) {
                continue;
            }
            if ( $state['apply'] && $root !== $path ) {
                // Recheck parents after visiting children, which may have been removed.
                $state['pending'][] = array( $path, true );
            }
            foreach ( $children as $child ) {
                $state['pending'][] = array( $path . '/' . $child, false );
            }
        }

        return $state;
    }
}

add_action( 'admin_menu', array( 'DPC_Divi_Cache_Cleanup', 'register_page' ) );
add_action( 'wp_ajax_dpc_divi_cache_cleanup', array( 'DPC_Divi_Cache_Cleanup', 'handle_request' ) );
