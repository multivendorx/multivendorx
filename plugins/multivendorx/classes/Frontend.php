<?php
/**
 * Frontend class file.
 *
 * @package MultiVendorX
 */

namespace MultiVendorX;

use MultiVendorX\Store\Store;
use MultiVendorX\Store\StoreUtil;

defined( 'ABSPATH' ) || exit;

/**
 * MultiVendorX Frontend class
 *
 * @class       Frontend class
 * @version     5.0.0
 * @author      MultiVendorX
 */
class Frontend {
    /**
     * Frontend class construct function
     */
    public function __construct() {
        // Redirect store dashboard page.
        add_filter( 'template_include', array( $this, 'store_dashboard_template' ) );
        add_filter( 'woocommerce_login_redirect', array( $this, 'redirect_store_dashboard' ), 10, 2 );
        add_filter( 'login_redirect', array( $this, 'redirect_store_dashboard' ), 10, 3 );

        // Modify related products section in single product page.
        add_filter( 'woocommerce_related_products', array( $this, 'show_related_products' ), 99, 3 );

        // Show message in cart page for multiple stores product.
        if ( ! empty( MultiVendorX()->setting->get_setting( 'store_order_display' ) ) ) {
            add_action( 'woocommerce_before_calculate_totals', array( $this, 'cart_items_sort_by_store' ), 10 );
            add_action( 'woocommerce_before_cart', array( $this, 'message_multiple_stores_cart' ), 10 );
            add_filter( 'render_block_woocommerce/cart-line-items-block', array( $this, 'message_multiple_stores_cart_block' ), 10 );
        }

        // Restrict product visibility on shop, cart, and checkout pages.
        add_action( 'woocommerce_product_query', array( $this, 'restrict_store_products_from_shop' ) );
        add_action( 'woocommerce_cart_loaded_from_session', array( $this, 'restrict_products_already_in_cart' ) );
        add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'restrict_products_from_cart' ), 10, 2 );
        add_action( 'woocommerce_checkout_process', array( $this, 'restrict_products_from_checkout' ) );

        // Store visitors stats data.
        add_action( 'template_redirect', array( $this, 'set_multivendorx_user_cookies' ), 10 );
        add_action( 'template_redirect', array( $this, 'multivendorx_store_visitors_stats' ), 20 );
        add_action( 'wp_enqueue_scripts', array( $this, 'load_scripts' ) );
        // user information before registration.
        add_filter( 'multivendorx_add_content_before_form', array( $this, 'add_woocommerce_login_form' ) );
        add_action( 'wp_enqueue_scripts', array( $this, 'add_registration_login_form_script' ) );

        // Restrict media for store dashboard.
        add_filter( 'ajax_query_attachments_args', array( $this, 'multivendorx_restrict_store_media' ) );

        add_filter( 'multivendorx_modify_permissions', array( $this, 'modify_permissions' ), 10 );
        add_filter( 'multivendorx_dashboard_menu', array( $this, 'hide_menu' ), 20 );
        add_filter( 'wp_insert_attachment_data', array( $this, 'attach_store_owner_id' ), 10, 1 );
        add_action( 'woocommerce_account_dashboard', array( $this, 'add_dashboard_button' ) );

        if ( is_plugin_active( 'woocommerce-product-stock-alert/product_stock_alert.php' ) ) {
            add_filter( 'notifima_permissions_check', array( $this, 'add_permission_capability' ), 10, 2 );
            add_filter( 'notifima_subscribers_args', array( $this, 'get_subscribers_args' ), 10, 2 );
        }
        if ( is_plugin_active( 'woocommerce-catalog-enquiry/Woocommerce_Catalog_Enquiry.php' ) ) {
            add_filter( 'catalogx_permissions_check', array( $this, 'add_permission_capability' ), 10, 2 );
            add_filter( 'catalogx_enquiry_query_args', array( $this, 'get_enquiry_args' ), 10, 2 );
        }
    }

    /**
     * Grant the active store owner the 'edit_stores' capability for notifima/catalogx contexts.
     *
     * @param array|string $capability Capability or capabilities being checked.
     * @param string       $context    Permission check context.
     * @return array|string
     */
    public function add_permission_capability( $capability, $context ) {
        if ( empty( $context ) ) {
            return $capability;
        }

        $active_store = MultiVendorX()->active_store;

        if ( empty( $active_store ) || ! StoreUtil::current_user_can_manage_store( $active_store ) ) {
            return $capability;
        }

        if ( in_array( $context, array( 'get_subscribers', 'get_enquiry_messages' ), true ) ) {
            $capability[] = 'edit_stores';
        }

        return $capability;
    }

    /**
     * Modify enquiry query arguments for the active store.
     *
     * @param array            $args    Query arguments.
     * @param \WP_REST_Request $request Request object.
     * @return array
     */
    public function get_enquiry_args( $args, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
        $store_id = MultiVendorX()->active_store;

        if ( $store_id ) {
            $args['product_ids'] = get_posts(
                array(
                    'post_type'      => 'product',
                    'post_status'    => 'any',
                    'fields'         => 'ids',
                    'posts_per_page' => -1,
                    'meta_query'     => array(
                        array(
                            'key'     => 'multivendorx_store_id',
                            'value'   => $store_id,
                            'compare' => '=',
                        ),
                    ),
                )
            );
        }

        return $args;
    }

    /**
     * Modify subscribers product query arguments.
     *
     * @param array            $args    Query arguments.
     * @param \WP_REST_Request $request Request object.
     * @return array
     */
    public function get_subscribers_args( $args, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
        $store_id = MultiVendorX()->active_store;

        if ( $store_id ) {
            $args['query']['meta_query'][] = array(
                'key'     => 'multivendorx_store_id',
                'value'   => $store_id,
                'compare' => '=',
            );
        }

        return $args;
    }

    /**
     * Apply under-review/suspended store restriction settings to the permissions array.
     *
     * @param array $permissions Default permission flags.
     * @return array
     */
    public function modify_permissions( $permissions ) {
        $review_settings  = MultiVendorX()->setting->get_setting( 'restriction_for_under_review', array() );
        $suspend_settings = MultiVendorX()->setting->get_setting( 'restriction_for_suspended', array() );

        if ( in_array( 'disable_payouts', $review_settings, true ) || in_array( 'disable_payouts', $suspend_settings, true ) ) {
            $permissions['disable_payouts'] = true;
        }

        if ( in_array( 'disable_product_upload', $review_settings, true ) ) {
            $permissions['disable_product_upload'] = true;
        }

        if ( in_array( 'disable_checkout', $suspend_settings, true ) ) {
            $permissions['disable_checkout'] = true;
        }

        if ( in_array( 'hide_store_products', $review_settings, true ) || in_array( 'hide_store_products', $suspend_settings, true ) ) {
            $permissions['hide_store_products'] = true;
        }

        return $permissions;
    }

    /**
     * Hide dashboard menu items disabled by the current store's permission restrictions.
     *
     * @param array $menu Dashboard menu items.
     * @return array
     */
    public function hide_menu( $menu ) {
        $permissions = MultiVendorX()->util->get_permissions();
        if ( $permissions['disable_payouts'] ) {
            unset( $menu['wallet'] );
        }

        if ( $permissions['hide_store_products'] ) {
            unset( $menu['products'] );
        }

        if ( $permissions['disable_product_upload'] ) {
            unset( $menu['products'] );
        }

        return $menu;
    }

	/**
	 * Load and enqueue frontend scripts for the store.
	 *
	 * This includes the general frontend scripts and
	 * the specific store products script.
	 *
	 * @return void
	 */
	public function load_scripts() {
		FrontendScripts::enqueue_script( 'multivendorx-store-products-script' );
        if ( is_account_page() ) {
            FrontendScripts::enqueue_style( 'multivendorx-store-tabs-style' );
        }
	}

    /**
     * Restrict store products from shop
     *
     * @param object $q Query object.
     * @return void
     */
    public function restrict_store_products_from_shop( $q ) {

        $products = wc_get_products(
            array(
				'limit'  => -1,
				'return' => 'ids',
            )
        );

        $exclude = array();

        foreach ( $products as $product_id ) {
            if ( StoreUtil::get_excluded_products( $product_id ) ) {
                $exclude[] = $product_id;
            }
        }

        if ( ! empty( $exclude ) ) {
            $q->set( 'post__not_in', $exclude );
        }
    }
    /**
     * Restrict products from cart
     *
     * @param bool $passed Passed.
     * @param int  $product_id Product ID.
     * @return bool
     */
    public function restrict_products_from_cart( $passed, $product_id ) {

        if ( StoreUtil::get_excluded_products( $product_id ) ) {
            wc_add_notice( __( 'This product cannot be purchased at the moment.', 'multivendorx' ), 'error' );
            return false;
        }

        return $passed;
    }

    /**
     * Restrict products already in cart
     *
     * @param object $cart Cart object.
     * @return void
     */
    public function restrict_products_already_in_cart( $cart ) {
        foreach ( $cart->get_cart() as $cart_key => $item ) {
            $product_id = $item['product_id'];

            if ( StoreUtil::get_excluded_products( $product_id ) ) {
                $cart->remove_cart_item( $cart_key );
            }
        }
    }

    /**
     * Restrict products from checkout
     */
    public function restrict_products_from_checkout() {

        foreach ( WC()->cart->get_cart() as $item ) {
            $product_id = $item['product_id'];

            if ( StoreUtil::get_excluded_products( $product_id ) ) {
                wc_add_notice( __( 'Checkout blocked: your cart contains products from a restricted store.', 'multivendorx' ), 'error' );
                break;
            }
        }
    }


	/**
	 * Show related products or not.
	 *
	 * @param array $query      Query args.
	 * @param int   $product_id Product ID.
	 * @return array Filtered related products IDs.
	 */
	public function show_related_products( $query, $product_id ) {

		if ( ! $product_id ) {
			return $query;
		}

		$related = MultiVendorX()->setting->get_setting( 'recommendation_source', '' );

		if ( 'none' === $related ) {
			return array();
		}

		if ( 'all_stores' === $related ) {
			return $query;
		}

		if ( 'same_store' !== $related ) {
			return $query;
		}

		$store = Store::get_store( $product_id, 'product' );
		if ( ! $store || ! $store->get_id() ) {
			return $query;
		}

		$products = wc_get_products(
			array(
				'status'     => 'publish',
				'limit'      => -1,
				'exclude'    => array( $product_id ),
				'return'     => 'ids',
				'meta_key'   => Utill::POST_META_SETTINGS['store_id'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $store->get_id(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'orderby'    => 'rand',
			)
		);

		return $products ? $products : $query;
	}

    /**
     * Message multiple stores cart
     */
    public function message_multiple_stores_cart() {
        $stores_in_cart = $this->get_stores_in_cart();
        if ( count( $stores_in_cart ) > 1 ) {
            wc_print_notice( esc_html__( 'Your cart has products from various stores. They’ll be processed and shipped individually, so expect more than one delivery.', 'multivendorx' ), 'notice' );
        }
    }

    /**
     * Message multiple stores cart block
     *
     * @param string $block_content Block content.
     *
     * @return string
     */
    public function message_multiple_stores_cart_block( $block_content ) {
        $message        = '';
        $stores_in_cart = $this->get_stores_in_cart();
        if ( count( $stores_in_cart ) > 1 ) {
            $message = __( 'Your cart has products from various stores. They’ll be processed and shipped individually, so expect more than one delivery.', 'multivendorx' );
        }
        return $message . $block_content;
    }

    /**
     * Get stores in cart
     *
     * @return array
     */
    public function get_stores_in_cart() {

        if ( ! is_object( WC()->cart ) ) {
            return array();
        }

        $stores = array();

        foreach ( WC()->cart->get_cart() as $cart_item ) {
            $store = Store::get_store( $cart_item['product_id'] ?? 0, 'product' );

            if ( $store && $store->get_id() ) {
                $stores[] = $store->get_id();
            }
        }

        return array_values( array_unique( $stores ) );
    }

    /**
     * Sort cart items by store
     *
     * @param object $cart Cart.
     */
    public function cart_items_sort_by_store( $cart ) {
        $store_groups   = array();
        $admin_products = array();

        foreach ( $cart->get_cart() as $cart_item_key => $cart_item ) {
            $store = Store::get_store( $cart_item['product_id'], 'product' );

            if ( $store ) {
                $store_groups[ $store->get_id() ][ $cart_item_key ] = $cart_item;
            } else {
                $admin_products[ $cart_item_key ] = $cart_item;
            }
        }

        $new_cart = array();

        foreach ( $store_groups as $cart_item_key => $items ) {
            foreach ( $items as $key => $item ) {
                $new_cart[ $key ] = $item;
            }
        }

        foreach ( $admin_products as $key => $item ) {
            $new_cart[ $key ] = $item;
        }

        $cart->cart_contents = $new_cart;
    }

    /**
     * Store dashboard template
     *
     * @param string $template Template.
     *
     * @return string
     */
    public function store_dashboard_template( $template ) {
        if ( is_user_logged_in() && Utill::is_store_dashboard() && in_array( 'administrator', MultiVendorX()->current_user->roles, true ) ) {
            wp_safe_redirect( admin_url() );
            exit;
        }
        if ( is_user_logged_in() && is_page() && Utill::is_store_dashboard() ) {
            return MultiVendorX()->plugin_path . 'templates/store/store-dashboard.php';
        }
        return $template;
    }

    /**
     * Redirect Store dashboard
     *
     * Handles both `login_redirect` (redirect, requested_redirect_to, user) and
     * `woocommerce_login_redirect` (redirect, user) - the freshly logged-in user
     * is read from whichever extra argument is a WP_User, never from
     * MultiVendorX()->current_user/active_store, since those are cached once on
     * `init` (before this request's login is processed) and are still the
     * pre-login/anonymous values when this filter runs.
     *
     * @param string $redirect redirect url.
     * @param mixed  ...$args  Remaining filter args; one of them is the logged-in WP_User.
     *
     * @return string
     */
    public function redirect_store_dashboard( $redirect, ...$args ) {
        if ( Utill::is_store_registration_page() ) {
            return $redirect;
        }

        $user = null;

        foreach ( $args as $arg ) {
            if ( $arg instanceof \WP_User ) {
                $user = $arg;
                break;
            }
        }

        if ( ! $user || ! in_array( 'store_owner', (array) $user->roles, true ) ) {
            return $redirect;
        }

        $active_store = get_user_meta( $user->ID, Utill::USER_SETTINGS_KEYS['active_store'], true );

        if ( ! $active_store ) {
            // Not set yet (e.g. first-ever login) - fall back to the user's first store,
            // same as FrontendScripts does when localizing the dashboard's own scripts.
            $store_ids = Store::get_store( $user->ID, 'user' );

            if ( empty( $store_ids ) ) {
                return $redirect;
            }

            $first_store  = reset( $store_ids );
            $active_store = $first_store['id'];
            update_user_meta( $user->ID, Utill::USER_SETTINGS_KEYS['active_store'], $active_store );
        }

        return get_permalink( MultiVendorX()->setting->get_setting( 'store_dashboard_page' ) );
    }

    /**
     * Set user cookies
     */
    public function set_multivendorx_user_cookies() {
        if ( is_product() || Utill::is_store_page() ) {
            $current_user_id = MultiVendorX()->current_user_id;
            $cookie_id       = '_multivendorx_user_cookie_' . $current_user_id;

            if ( ! headers_sent() ) {
                $secure       = ( 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ) );
                $cookie_value = filter_input( INPUT_COOKIE, $cookie_id );

                if ( ! $cookie_value ) {
                    $cookie_value = uniqid( 'multivendorx_cookie', true );
                }

                setcookie(
                    $cookie_id,
                    $cookie_value,
                    time() + YEAR_IN_SECONDS,
                    COOKIEPATH,
                    COOKIE_DOMAIN,
                    $secure,
                    true
                );
            }
        }
    }
	/**
	 * Track store visitors statistics
	 *
	 * Records visitor data when viewing a product or store page
	 *
	 * @return void
	 */
    public function multivendorx_store_visitors_stats() {
        $store_page = Utill::is_store_page();
        if ( ! is_product() || ! $store_page ) {
            return;
        }
        $product_store = false;

        if ( is_product() ) {
            global $post;
            $product_store = Store::get_store( $post->ID, 'product' );
        } elseif ( $store_page ) {
            $product_store = $store_page;
        }

        $user_id     = MultiVendorX()->current_user_id;
        $user_cookie = filter_input( INPUT_COOKIE, '_multivendorx_user_cookie_' . $user_id );

        if ( $product_store && $user_cookie ) {
            $ip_data = $this->get_visitor_ip_data();

            if ( ! empty( $ip_data ) && 'success' === $ip_data->status ) {
                $ip_data->user_id     = $user_id;
                $ip_data->user_cookie = $user_cookie;
                $ip_data->session_id  = session_id();

                $this->multivendorx_save_visitor_stats(
                    $product_store->get_id(),
                    $ip_data
                );
            }
        }
    }
	/**
	 * Get visitor IP geolocation data
	 *
	 * Uses ip-api.com service to get location data for visitor IP
	 * Results are cached for 2 months
	 *
	 * @return object|void IP data object with status, country, city, etc.
	 */
    public function get_visitor_ip_data() {
        if ( ! class_exists( 'WC_Geolocation', false ) ) {
            include_once WC_ABSPATH . 'includes/class-wc-geolocation.php';
        }
        $e          = new \WC_Geolocation();
        $ip_address = $e->get_ip_address();
        if ( $ip_address ) {
            if ( get_transient( 'multivendorx_' . $ip_address ) ) {
                $data = get_transient( 'multivendorx_' . $ip_address );
				if ( 'error' !== $data->status ) {
					return $data;
				}
            }
            $service_endpoint = 'https://ip-api.com/json/%s';
            $response         = wp_safe_remote_get( sprintf( $service_endpoint, $ip_address ), array( 'timeout' => 2 ) );
            if ( ! is_wp_error( $response ) && $response['body'] ) {
                set_transient( 'multivendorx_' . $ip_address, json_decode( $response['body'] ), 2 * MONTH_IN_SECONDS );
                return json_decode( $response['body'] );
            } else {
                $data         = new \stdClass();
                $data->status = 'error';
                set_transient( 'multivendorx_' . $ip_address, $data, 2 * MONTH_IN_SECONDS );
                return $data;
            }
        }
    }

	/**
	 * Save visitor stats for store.
	 *
	 * @since 3.0.0
	 * @param int   $store_id Store ID.
	 * @param array $visitor_data     Visitor data object.
	 */
	public function multivendorx_save_visitor_stats( $store_id, $visitor_data ) {
		global $wpdb;

		$table_name = $wpdb->prefix . Utill::TABLES['visitors_stats'];

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->prepare(
                'INSERT INTO %i
            ( store_id
            , user_id
            , user_cookie
            , session_id
            , ip
            , lat
            , lon
            , city
            , zip
            , regionCode
            , region
            , countryCode
            , country
            , isp
            , timezone
            ) VALUES ( %d
            , %d
            , %s
            , %s
            , %s
            , %s
            , %s
            , %s
            , %s
            , %s
            , %s
            , %s
            , %s
            , %s
            , %s
            ) ON DUPLICATE KEY UPDATE `created` = now()',
                $table_name,
                $store_id,
                $visitor_data->user_id,
                $visitor_data->user_cookie,
                $visitor_data->session_id,
                $visitor_data->query,
                $visitor_data->lat,
                $visitor_data->lon,
                $visitor_data->city,
                $visitor_data->zip,
                $visitor_data->region,
                $visitor_data->regionName, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
                $visitor_data->countryCode, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
                $visitor_data->country,
                $visitor_data->isp,
                $visitor_data->timezone
            )
		);
	}

	/**
	 * Render WooCommerce login form or welcome message for MultiVendorX registration.
	 *
	 * @param string $content Original content passed by the filter (unused).
	 * @return string Rendered login or welcome HTML.
	 */
	public function add_woocommerce_login_form( $content ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		ob_start();

		if ( is_user_logged_in() ) {
			?>
        <p class="woocommerce">
            <?php
            printf(
                /* translators: %s: Current user display name */
                esc_html__( " %s you're one step away from setting up your store. Fill in your business information below to get started.", 'multivendorx' ),
                esc_html( MultiVendorX()->current_user->display_name )
            );
			?>
        </p>
			<?php
		} else {
			ob_start();
			wc_get_template( 'myaccount/form-login.php' );
			$login_form = ob_get_clean();

			// `wc_get_template( 'myaccount/form-login.php' )` renders a real `<form>`, but this whole
			// block is itself content of one VuloForm field, inside VuloForm's own `<form>`
			// (`LoginField::render()`) -- nested `<form>` elements are invalid HTML, and a browser's
			// parser closes the OUTER form early as soon as it hits this inner form's closing tag, which
			// breaks VuloForm's page-break/multi-page navigation (everything after that point, including
			// further pages and the Prev/Next/Submit buttons, ends up outside the real form element).
			// Unwrapped to a plain `.multivendorx-login-form` `<div>` instead --
			// `self::add_registration_login_form_script()` is what makes clicking inside it still
			// actually submit the login.
			$login_form = (string) preg_replace( '/<form\b[^>]*>/i', '<div class="multivendorx-login-form">', $login_form, 1 );
			$login_form = (string) preg_replace( '/<\/form>/i', '</div>', $login_form, 1 );
            $login_form = (string) preg_replace( '/<input[^>]*\bname=(["\'])_wp_http_referer\1[^>]*>/i', '', $login_form );
			?>
			<div class="multivendorx-registration woocommerce">
            <h3><?php esc_html_e( 'Create your account', 'multivendorx' ); ?></h3>
            <p><?php esc_html_e( 'Start by setting up a free account. If you already have one, just sign in.', 'multivendorx' ); ?></p>
            <div class="multivendorx-tabs">
                <div class="multivendorx-tab active" data-tab="login"><?php esc_html_e( 'Already have an account', 'multivendorx' ); ?></div>
                <div class="multivendorx-tab" data-tab="register"><?php esc_html_e( 'New here? Sign up', 'multivendorx' ); ?></div>
            </div>

            <?php echo $login_form; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wc_get_template()'s own output, already escaped by that WooCommerce template; only the <form>/<div> wrapper tag is replaced above. ?>
        </div>
			<?php
		}

		return ob_get_clean();
	}

	/**
	 * Enqueues `public/js/registration-login-form.js` (built to
	 * `assets/js/public/multivendorx-registration-login-form.min.js`, registered in
	 * `FrontendScripts::register_frontend_scripts()`), which submits the account/login section's
	 * WooCommerce login form (`add_woocommerce_login_form()`) on click, as a real, standalone
	 * `<form>` it creates and submits itself.
	 *
	 * That section is rendered inside the store registration form's VuloForm embed
	 * (`Integrations\VuloForm\LoginField::render()`), itself inside VuloForm's own `<form>` -- so
	 * the WooCommerce login form can't keep its own native `<form>` tag there (nested `<form>`
	 * elements are invalid HTML; a browser closes the OUTER form as soon as it hits the inner
	 * one's closing tag, which breaks VuloForm's own page-break/multi-page navigation by orphaning
	 * everything after that point outside the real form). `add_woocommerce_login_form()` already
	 * unwraps it to a plain `.multivendorx-login-form` `<div>` for that reason; this script is what
	 * makes clicking inside it still actually submit the login.
	 *
	 * @return void
	 */
	public function add_registration_login_form_script() {
		FrontendScripts::enqueue_script( 'multivendorx-registration-login-form-script' );
	}

    /**
     * Scope the media library (Add Media modal) to the user's own store.
     *
     * @param array $query WP_Query args for the media library AJAX request.
     * @return array
     */
    public function multivendorx_restrict_store_media( $query ) {
        $roles       = (array) MultiVendorX()->current_user->roles;
        $staff_roles = array( 'store_manager', 'product_manager', 'customer_support', 'order_assistant', 'inactive_staff' );

        if ( in_array( 'store_owner', $roles, true ) ) {
            $query['author'] = MultiVendorX()->current_user_id;
        } elseif ( array_intersect( $staff_roles, $roles ) ) {
            $primary_owner   = StoreUtil::get_primary_owner( MultiVendorX()->active_store );
            $query['author'] = $primary_owner ? (int) $primary_owner : 0;
        }

        return $query;
    }

    /**
     * Attribute a staff-uploaded attachment to the store's primary owner and track media usage.
     *
     * @param array $attachment_data Attachment data to be inserted.
     * @return array
     */
    public function attach_store_owner_id( $attachment_data ) {
        if ( ! empty( array_intersect( array( 'store_manager', 'product_manager', 'customer_support', 'order_assistant', 'inactive_staff' ), MultiVendorX()->current_user->roles ) ) ) {
            $store         = new Store( MultiVendorX()->active_store );
            $primary_owner = StoreUtil::get_primary_owner( MultiVendorX()->active_store );

            if ( ! empty( $primary_owner ) ) {
                $attachment_data['post_author'] = (int) $primary_owner;
            }

            $total_size = $this->get_user_media_space_used( $primary_owner );
            if ( $store->exists() ) {
                $store->update_meta( 'media_space_used', $total_size );
            }
        }
        return $attachment_data;
    }

    /**
     * Calculate total media library disk space (in MB) used by a user's attachments.
     *
     * @param int $user_id User ID.
     * @return float Size in megabytes.
     */
    public function get_user_media_space_used( $user_id ) {
        $attachments = get_posts(
            array(
				'post_type'      => 'attachment',
				'posts_per_page' => -1,
				'author'         => $user_id,
				'fields'         => 'ids',
            )
        );

        $total_size = 0;
        foreach ( $attachments as $attachment_id ) {
            $file_path = get_attached_file( $attachment_id );
            if ( file_exists( $file_path ) ) {
                $total_size += filesize( $file_path );
            }
        }

        // Return size in MB.
        return round( $total_size / 1024 / 1024, 2 );
    }
    /**
     * Show a "Manage your store" button on the WooCommerce My Account dashboard for store owners.
     *
     * @return void
     */
    public function add_dashboard_button() {

        $user = MultiVendorX()->current_user;

        if ( ! in_array( 'store_owner', (array) $user->roles, true ) ) {
            return;
        }

        $dashboard_url = get_permalink( MultiVendorX()->setting->get_setting( 'store_dashboard_page' ) );

        echo '<h3>' . esc_html__( 'Manage your store', 'multivendorx' ) . '</h3>';

        echo '<p>' . esc_html__( 'To view orders, manage products, and access your full store settings, visit your store dashboard.', 'multivendorx' ) . '</p>';

        echo '<a href="' . esc_url( $dashboard_url ) . '" class="button button-primary">';
        echo esc_html__( 'Go to store dashboard', 'multivendorx' );
        echo '</a>';
    }
}
