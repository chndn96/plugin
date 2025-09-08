<?php
/*
Plugin Name: Dolibarr Integration
Description: Basic WooCommerce to Dolibarr order sync via REST API.
Version: 1.0
Author: Your Name
*/

// Bypass SSL verification for local testing (remove in production)
if (defined('WP_DEBUG') && WP_DEBUG) {
    add_filter('https_ssl_verify', '__return_false');
}

// Hook into WooCommerce order status change
add_action('woocommerce_order_status_processing', 'sync_woo_order_to_dolibarr');

function sync_woo_order_to_dolibarr($order_id) {
    error_log('Dolibarr Integration: Sync started for order ID ' . $order_id);
    $order = wc_get_order($order_id);
    if (!$order) {
        error_log('Dolibarr Integration: Invalid order ID ' . $order_id);
        return;
    }

    error_log('Dolibarr Integration: Order data: ' . print_r($order->get_data(), true));
    $email = $order->get_billing_email() ?: 'no-email@default.com'; // Fallback for empty email
    $name = $order->get_billing_company() ?: ($order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ?: 'Unknown Customer_' . $order_id); // Fallback with order ID
    error_log('Dolibarr Integration: Customer email: ' . $email . ', Name: ' . $name);

    $socid = get_or_create_dolibarr_thirdparty($email, $name);
    if (!$socid) {
        error_log('Dolibarr Integration: Failed to get/create thirdparty for order ' . $order_id);
        return;
    }
    error_log('Dolibarr Integration: Thirdparty ID: ' . $socid);

    $doli_order_data = array(
        'socid' => $socid,
        'date' => time(),
        'type' => 0,
        'note_private' => 'Order from WooCommerce #' . $order_id,
    );
    error_log('Dolibarr Integration: Order data sent: ' . print_r($doli_order_data, true));

    $response = wp_remote_post(DOLIBARR_URL . 'api/index.php/orders', array(
        'headers' => array(
            'DOLAPIKEY' => DOLIBARR_API_KEY,
            'Content-Type' => 'application/json',
        ),
        'body' => json_encode($doli_order_data),
        'timeout' => 30,
    ));
    error_log('Dolibarr Integration: Order creation response: ' . print_r($response, true));

    if (is_wp_error($response)) {
        error_log('Dolibarr Integration: WP error creating order for Woo #' . $order_id . ': ' . $response->get_error_message());
        return;
    }
    $response_code = wp_remote_retrieve_response_code($response);
    if ($response_code !== 200) {
        error_log('Dolibarr Integration: Failed to create order for Woo #' . $order_id . ' - Code: ' . $response_code . ', Body: ' . wp_remote_retrieve_body($response));
        return;
    }

    $response_body = wp_remote_retrieve_body($response);
    $doli_order_id = json_decode($response_body) ?: false; // Handle scalar response
    if ($doli_order_id === false || !is_numeric($doli_order_id)) {
        error_log('Dolibarr Integration: Invalid order ID response for Woo #' . $order_id . ': ' . print_r($response_body, true));
        return;
    }
    error_log('Dolibarr Integration: Created Dolibarr order ID: ' . $doli_order_id);

    foreach ($order->get_items() as $item_id => $item) {
        if (!($item instanceof WC_Order_Item_Product)) {
            error_log('Dolibarr Integration: Item ' . $item_id . ' is not a product item in order ' . $order_id);
            continue;
        }

        $product = $item->get_product() ?: wc_get_product($item->get_product_id());
        if (!$product) {
            error_log('Dolibarr Integration: Failed to load product for item ' . $item_id . ' in order ' . $order_id);
            continue;
        }
        $sku = $product->get_sku();
        if (empty($sku)) {
            error_log('Dolibarr Integration: No SKU for product ' . $product->get_id() . ' in order ' . $order_id);
            continue;
        }

        $product_id = get_dolibarr_product_id_by_ref($sku);
        if (!$product_id) {
            error_log('Dolibarr Integration: Product not found in Dolibarr for SKU ' . $sku . ' in order ' . $order_id . '. Skipping line.');
            continue; // Skip to next item instead of stopping
        }
        error_log('Dolibarr Integration: Product ID for SKU ' . $sku . ': ' . $product_id);

        $line_data = array(
            'fk_product' => $product_id,
            'qty' => $item->get_quantity(),
            'subprice' => $item->get_subtotal() / max(1, $item->get_quantity()),
            'tva_tx' => 20,
        );
        $line_response = wp_remote_post(DOLIBARR_URL . 'api/index.php/orders/' . $doli_order_id . '/lines', array(
            'headers' => array(
                'DOLAPIKEY' => DOLIBARR_API_KEY,
                'Content-Type' => 'application/json',
            ),
            'body' => json_encode($line_data),
            'timeout' => 30,
        ));
        error_log('Dolibarr Integration: Line creation response for SKU ' . $sku . ': ' . print_r($line_response, true));

        if (is_wp_error($line_response) || wp_remote_retrieve_response_code($line_response) !== 200) {
            error_log('Dolibarr Integration: Failed to add line for product ' . $sku . ' in order ' . $order_id . ' - Code: ' . wp_remote_retrieve_response_code($line_response) . ', Body: ' . wp_remote_retrieve_body($line_response));
        }
    }

    $validate_response = wp_remote_post(DOLIBARR_URL . 'api/index.php/orders/' . $doli_order_id . '/validate', array(
        'headers' => array(
            'DOLAPIKEY' => DOLIBARR_API_KEY,
            'Content-Type' => 'application/json',
        ),
        'body' => json_encode(array('notrigger' => 0)),
        'timeout' => 30,
    ));
    error_log('Dolibarr Integration: Validate response: ' . print_r($validate_response, true));

    if (is_wp_error($validate_response) || wp_remote_retrieve_response_code($validate_response) !== 200) {
        error_log('Dolibarr Integration: Failed to validate order ' . $doli_order_id . ' - Code: ' . wp_remote_retrieve_response_code($validate_response) . ', Body: ' . wp_remote_retrieve_body($validate_response));
    }

    $order->add_order_note('Synced to Dolibarr order #' . $doli_order_id);
    error_log('Dolibarr Integration: Sync completed for order ' . $order_id);
}

// Helper: Get or create thirdparty
function get_or_create_dolibarr_thirdparty($email, $name) {
    error_log('Dolibarr Integration: Searching thirdparty for email ' . $email);
    $search_response = wp_remote_get(DOLIBARR_URL . 'api/index.php/thirdparties?email=' . urlencode($email), array(
        'headers' => array('DOLAPIKEY' => DOLIBARR_API_KEY),
        'timeout' => 30,
    ));
    error_log('Dolibarr Integration: Thirdparty search response: ' . print_r($search_response, true));

    if (!is_wp_error($search_response) && wp_remote_retrieve_response_code($search_response) === 200) {
        $thirdparties = json_decode(wp_remote_retrieve_body($search_response), true);
        if (!empty($thirdparties)) {
            // Check for exact email match
            foreach ($thirdparties as $thirdparty) {
                if (strtolower($thirdparty['email']) === strtolower($email)) {
                    error_log('Dolibarr Integration: Found exact thirdparty ID: ' . $thirdparty['id']);
                    return $thirdparty['id'];
                }
            }
            error_log('Dolibarr Integration: No exact email match found, proceeding to create');
        }
    } else if (!is_wp_error($search_response) && wp_remote_retrieve_response_code($search_response) === 404) {
        error_log('Dolibarr Integration: No thirdparties found, proceeding to create');
    } else {
        error_log('Dolibarr Integration: Thirdparty search failed: ' . print_r($search_response, true));
    }

    // Ensure name is not empty
    $name = empty($name) ? 'Default Customer_' . time() : $name;
    error_log('Dolibarr Integration: Creating thirdparty with name ' . $name . ' and email ' . $email);
    $data = array(
        'name' => $name,
        'email' => $email,
        'client' => 1,
        'code_client' => 'auto',
    );

    $create_response = wp_remote_post(DOLIBARR_URL . 'api/index.php/thirdparties', array(
        'headers' => array(
            'DOLAPIKEY' => DOLIBARR_API_KEY,
            'Content-Type' => 'application/json',
        ),
        'body' => json_encode($data),
        'timeout' => 30,
    ));
    error_log('Dolibarr Integration: Thirdparty create response: ' . print_r($create_response, true));

    if (is_wp_error($create_response)) {
        error_log('Dolibarr Integration: WP error creating thirdparty for ' . $email . ': ' . $create_response->get_error_message());
        return false;
    }
    $response_code = wp_remote_retrieve_response_code($create_response);
    if ($response_code !== 200) {
        error_log('Dolibarr Integration: Failed to create thirdparty for ' . $email . ' - Code: ' . $response_code . ', Body: ' . wp_remote_retrieve_body($create_response));
        return false;
    }

    // Handle scalar ID response
    $thirdparty_id = json_decode(wp_remote_retrieve_body($create_response));
    if ($thirdparty_id && is_numeric($thirdparty_id)) {
        error_log('Dolibarr Integration: Created thirdparty ID: ' . $thirdparty_id);
        return $thirdparty_id;
    }
    error_log('Dolibarr Integration: Invalid thirdparty ID response: ' . wp_remote_retrieve_body($create_response));
    return false;
}

// Helper: Get product ID by ref (SKU)
function get_dolibarr_product_id_by_ref($ref) {
    error_log('Dolibarr Integration: Searching product for ref ' . $ref);
    $response = wp_remote_get(DOLIBARR_URL . 'api/index.php/products?sqlfilters=(t.ref%3A=%3A\'' . urlencode($ref) . '\')', array(
        'headers' => array('DOLAPIKEY' => DOLIBARR_API_KEY),
        'timeout' => 30,
    ));
    error_log('Dolibarr Integration: Product search response: ' . print_r($response, true));

    if (is_wp_error($response)) {
        error_log('Dolibarr Integration: WP error searching product for ref ' . $ref . ': ' . $response->get_error_message());
        return false;
    }
    if (wp_remote_retrieve_response_code($response) !== 200) {
        error_log('Dolibarr Integration: Failed to search product for ref ' . $ref . ' - Code: ' . wp_remote_retrieve_response_code($response) . ', Body: ' . wp_remote_retrieve_body($response));
        return false;
    }

    $products = json_decode(wp_remote_retrieve_body($response), true);
    if (!empty($products)) {
        error_log('Dolibarr Integration: Found product ID: ' . $products[0]['id']);
        return $products[0]['id'];
    }
    error_log('Dolibarr Integration: No product found for ref ' . $ref);
    return false;
}