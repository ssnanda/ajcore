<?php
/**
 * Provider-oriented product feeds backed by the synced AJCore Stripe catalog.
 *
 * @package AJCore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const AJCORE_PRODUCT_FEEDS_OPTION = 'ajcore_product_feeds';

function ajcore_product_feed_providers() {
	return apply_filters(
		'ajcore_product_feed_providers',
		array(
			'openai' => array(
				'label'   => 'OpenAI / ChatGPT',
				'formats' => array( 'csv', 'jsonl' ),
			),
		)
	);
}

function ajcore_product_feed_slug( $value, $fallback ) {
	$value = trim( (string) $value, " \t\n\r\0\x0B/" );
	$value = implode( '/', array_filter( array_map( 'sanitize_title', explode( '/', $value ) ) ) );
	return '' !== $value ? $value : $fallback;
}

function ajcore_product_feeds_get() {
	$raw      = get_option( AJCORE_PRODUCT_FEEDS_OPTION, array() );
	$raw      = is_array( $raw ) ? $raw : array();
	$site     = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	$defaults = array(
		'enabled'          => false,
		'seller_name'      => $site,
		'brand'            => $site,
		'target_countries' => array( 'US' ),
		'store_country'    => 'US',
		'format'           => 'csv',
		'csv_slug'         => 'feeds/openai/products.csv',
		'jsonl_slug'       => 'feeds/openai/products.jsonl',
		'selected_prices'  => array(),
	);
	$openai   = isset( $raw['providers']['openai'] ) && is_array( $raw['providers']['openai'] ) ? $raw['providers']['openai'] : array();
	$openai   = wp_parse_args( $openai, $defaults );
	$countries = array_values( array_unique( array_filter( array_map( static function ( $country ) {
		$country = strtoupper( sanitize_text_field( (string) $country ) );
		return preg_match( '/^[A-Z]{2}$/', $country ) ? $country : '';
	}, (array) $openai['target_countries'] ) ) ) );
	$openai['enabled']          = ! empty( $openai['enabled'] );
	$openai['seller_name']      = sanitize_text_field( (string) $openai['seller_name'] );
	$openai['brand']            = sanitize_text_field( (string) $openai['brand'] );
	$openai['target_countries'] = $countries ? $countries : array( 'US' );
	$openai['store_country']    = preg_match( '/^[A-Z]{2}$/', strtoupper( (string) $openai['store_country'] ) ) ? strtoupper( (string) $openai['store_country'] ) : 'US';
	$openai['format']           = 'jsonl' === $openai['format'] ? 'jsonl' : 'csv';
	$openai['csv_slug']         = ajcore_product_feed_slug( $openai['csv_slug'], $defaults['csv_slug'] );
	$openai['jsonl_slug']       = ajcore_product_feed_slug( $openai['jsonl_slug'], $defaults['jsonl_slug'] );
	$openai['selected_prices']  = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', (array) $openai['selected_prices'] ) ) ) );
	return array( 'providers' => array( 'openai' => $openai ) );
}

function ajcore_product_feeds_save_openai( $values ) {
	$current = ajcore_product_feeds_get();
	$current['providers']['openai'] = array_merge( $current['providers']['openai'], (array) $values );
	update_option( AJCORE_PRODUCT_FEEDS_OPTION, $current, false );
	return ajcore_product_feeds_get()['providers']['openai'];
}

function ajcore_product_feed_url( $provider = 'openai', $format = '' ) {
	$settings = ajcore_product_feeds_get()['providers'][ $provider ] ?? array();
	$format   = $format ?: ( $settings['format'] ?? 'csv' );
	$slug     = $settings[ $format . '_slug' ] ?? 'feeds/' . $provider . '/products.' . $format;
	return home_url( '/' . ltrim( $slug, '/' ) );
}

function ajcore_product_feed_prices() {
	$cache    = get_option( 'ajforms_stripe_products_cache', array() );
	$settings = ajcore_product_feeds_get()['providers']['openai'];
	$selected = array_flip( $settings['selected_prices'] );
	return array_values( array_filter( (array) ( $cache['prices'] ?? array() ), static function ( $price ) use ( $selected ) {
		return is_array( $price ) && ! empty( $price['id'] ) && isset( $selected[ (string) $price['id'] ] );
	} ) );
}

function ajcore_product_feed_product_url( $price ) {
	$price_id = (string) ( $price['id'] ?? '' );
	$page_id  = function_exists( 'ajcore_product_catalog_page_for_price' ) ? ajcore_product_catalog_page_for_price( $price_id ) : 0;
	if ( $page_id ) {
		return get_permalink( $page_id );
	}
	if ( ! empty( $price['product_url'] ) ) {
		return esc_url_raw( $price['product_url'] );
	}
	$listing = function_exists( 'ajcore_product_catalog_listing_page_id' ) ? ajcore_product_catalog_listing_page_id() : 0;
	return $listing ? add_query_arg( 'price_id', rawurlencode( $price_id ), get_permalink( $listing ) ) : home_url( '/' );
}

function ajcore_product_feed_record( $price ) {
	$settings    = ajcore_product_feeds_get()['providers']['openai'];
	$metadata    = is_array( $price['product_metadata'] ?? null ) ? $price['product_metadata'] : array();
	$name        = function_exists( 'ajcore_product_display_name' ) ? ajcore_product_display_name( $price ) : (string) ( $price['product_name'] ?? '' );
	$description = trim( wp_strip_all_tags( (string) ( $price['product_description'] ?? $price['product_summary'] ?? '' ) ) );
	$interval    = sanitize_key( (string) ( $price['recurring_interval'] ?? '' ) );
	$count       = max( 1, absint( $price['recurring_interval_count'] ?? 1 ) );
	if ( $interval ) {
		$description .= ( $description ? ' ' : '' ) . sprintf( 'Recurring billing: every %d %s%s.', $count, $interval, 1 === $count ? '' : 's' );
	}
	$required_price = sanitize_text_field( (string) ( $price['requires_price_id'] ?? '' ) );
	if ( $required_price ) {
		$setup = ajcore_product_catalog_price_row( $required_price );
		if ( $setup ) {
			$setup_amount = number_format( (float) ( $setup['amount'] ?? 0 ), 2, '.', '' ) . ' ' . strtoupper( (string) ( $setup['currency'] ?? 'USD' ) );
			$description .= ( $description ? ' ' : '' ) . 'Mandatory setup fee: ' . $setup_amount . '.';
		}
	}
	$images   = array_values( array_filter( array_map( 'esc_url_raw', (array) ( $price['product_images'] ?? array() ) ) ) );
	$amount   = number_format( (float) ( $price['amount'] ?? 0 ), 2, '.', '' );
	$currency = strtoupper( sanitize_key( (string) ( $price['currency'] ?? 'USD' ) ) );
	$record   = array(
		'item_id'             => (string) $price['id'],
		'title'               => $name,
		'description'         => $description,
		'url'                 => ajcore_product_feed_product_url( $price ),
		'brand'               => $settings['brand'],
		'seller_name'         => $settings['seller_name'],
		'image_url'           => $images[0] ?? '',
		'availability'        => ! empty( $price['product_active'] ) && ! empty( $price['price_active'] ) ? 'in_stock' : 'out_of_stock',
		'price'               => $amount . ' ' . $currency,
		'target_countries'    => $settings['target_countries'],
		'store_country'       => $settings['store_country'],
		'is_eligible_search'  => true,
		'is_eligible_checkout'=> false,
	);
	$product_id = sanitize_text_field( (string) ( $price['product_id'] ?? '' ) );
	$siblings   = array_filter( ajcore_product_feed_prices(), static function ( $candidate ) use ( $product_id ) { return $product_id && $product_id === (string) ( $candidate['product_id'] ?? '' ); } );
	if ( count( $siblings ) > 1 ) {
		$record['group_id']               = $product_id;
		$record['listing_has_variations'] = true;
		$record['variant_dict']           = array( 'price' => (string) ( $price['nickname'] ?? $record['price'] ) );
	}
	$category = trim( (string) ( $metadata['category'] ?? '' ) );
	if ( function_exists( 'ajcore_product_catalog_price_categories' ) ) {
		$catalog        = ajcore_product_catalog_get();
		$category_names = array();
		foreach ( ajcore_product_catalog_price_categories( $price, $catalog ) as $category_slug ) {
			$name = $category_slug;
			foreach ( (array) $catalog['categories'] as $catalog_category ) {
				if ( ( $catalog_category['slug'] ?? '' ) === $category_slug ) { $name = $catalog_category['name']; break; }
			}
			$category_names[] = $name;
		}
		if ( $category_names ) { $category = implode( ' > ', $category_names ); }
	}
	if ( $category ) {
		$record['product_category'] = str_replace( ',', ' >', $category );
	}
	if ( count( $images ) > 1 ) {
		$record['additional_image_urls'] = array_slice( $images, 1 );
	}
	return apply_filters( 'ajcore_product_feed_record', $record, $price, 'openai' );
}

function ajcore_product_feed_records() {
	return array_map( 'ajcore_product_feed_record', ajcore_product_feed_prices() );
}

function ajcore_product_feed_validation() {
	$settings = ajcore_product_feeds_get()['providers']['openai'];
	$errors   = array();
	if ( '' === $settings['seller_name'] ) { $errors[] = __( 'Seller name is required.', 'ajforms' ); }
	if ( '' === $settings['brand'] ) { $errors[] = __( 'Brand is required.', 'ajforms' ); }
	if ( empty( $settings['selected_prices'] ) ) { $errors[] = __( 'Select at least one In Feed price.', 'ajforms' ); }
	foreach ( ajcore_product_feed_records() as $record ) {
		foreach ( array( 'item_id', 'title', 'description', 'url', 'brand', 'seller_name', 'image_url', 'availability', 'price', 'target_countries', 'store_country' ) as $field ) {
			if ( empty( $record[ $field ] ) ) { $errors[] = sprintf( __( '%1$s: %2$s is required.', 'ajforms' ), $record['item_id'] ?: __( 'Feed item', 'ajforms' ), $field ); }
		}
	}
	return array_values( array_unique( $errors ) );
}

function ajcore_product_feed_output( $format ) {
	$records = ajcore_product_feed_records();
	if ( 'jsonl' === $format ) {
		return implode( "\n", array_map( static function ( $record ) { return wp_json_encode( $record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); }, $records ) ) . ( $records ? "\n" : '' );
	}
	$fields = array( 'item_id', 'group_id', 'listing_has_variations', 'variant_dict', 'title', 'description', 'url', 'brand', 'seller_name', 'image_url', 'additional_image_urls', 'availability', 'price', 'product_category', 'target_countries', 'store_country', 'is_eligible_search', 'is_eligible_checkout' );
	$stream = fopen( 'php://temp', 'r+' );
	fputcsv( $stream, $fields );
	foreach ( $records as $record ) {
		$row = array();
		foreach ( $fields as $field ) {
			$value = $record[ $field ] ?? '';
			if ( is_array( $value ) ) { $value = in_array( $field, array( 'target_countries', 'variant_dict' ), true ) ? wp_json_encode( $value, JSON_UNESCAPED_SLASHES ) : implode( ',', $value ); }
			if ( is_bool( $value ) ) { $value = $value ? 'true' : 'false'; }
			$row[] = $value;
		}
		fputcsv( $stream, $row );
	}
	rewind( $stream );
	$output = stream_get_contents( $stream );
	fclose( $stream );
	return $output;
}

function ajcore_product_feed_maybe_serve() {
	if ( is_admin() ) { return; }
	$settings = ajcore_product_feeds_get()['providers']['openai'];
	$preview = ! empty( $_GET['preview'] ) && current_user_can( 'manage_options' );
	if ( empty( $settings['enabled'] ) && ! $preview ) { return; }
	$path = trim( (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ), '/' );
	$home_path = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
	if ( $home_path && 0 === strpos( $path . '/', $home_path . '/' ) ) {
		$path = trim( substr( $path, strlen( $home_path ) ), '/' );
	}
	foreach ( array( 'csv', 'jsonl' ) as $format ) {
		if ( $path !== $settings[ $format . '_slug' ] ) { continue; }
		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: ' . ( 'csv' === $format ? 'text/csv' : 'application/x-ndjson' ) . '; charset=utf-8' );
		header( 'Content-Disposition: ' . ( isset( $_GET['download'] ) ? 'attachment' : 'inline' ) . '; filename="products.' . $format . '"' );
		echo ajcore_product_feed_output( $format ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- machine-readable response.
		exit;
	}
}
add_action( 'template_redirect', 'ajcore_product_feed_maybe_serve', 0 );

function ajcore_product_feed_shortcode() {
	$records = ajcore_product_feed_records();
	if ( empty( $records ) ) { return '<p>' . esc_html__( 'No products are currently included in this feed.', 'ajforms' ) . '</p>'; }
	ob_start();
	?>
	<div class="ajcore-product-feed"><table><thead><tr><th><?php esc_html_e( 'Product', 'ajforms' ); ?></th><th><?php esc_html_e( 'Price', 'ajforms' ); ?></th><th><?php esc_html_e( 'Availability', 'ajforms' ); ?></th></tr></thead><tbody>
	<?php foreach ( $records as $record ) : ?><tr><td><a href="<?php echo esc_url( $record['url'] ); ?>"><?php echo esc_html( $record['title'] ); ?></a><br><small><?php echo esc_html( $record['description'] ); ?></small></td><td><?php echo esc_html( $record['price'] ); ?></td><td><?php echo esc_html( str_replace( '_', ' ', $record['availability'] ) ); ?></td></tr><?php endforeach; ?>
	</tbody></table></div>
	<?php
	return ob_get_clean();
}
add_shortcode( 'ajcore_product_feed', 'ajcore_product_feed_shortcode' );

function ajcore_product_feed_admin_actions() {
	if ( ! current_user_can( 'manage_options' ) || empty( $_POST['ajcore_product_feed_action'] ) ) { return; }
	check_admin_referer( 'ajcore_save_product_feed', 'ajcore_product_feed_nonce' );
	$action = sanitize_key( wp_unslash( $_POST['ajcore_product_feed_action'] ) );
	if ( 'save' === $action ) {
		$countries = preg_split( '/[\s,]+/', (string) wp_unslash( $_POST['target_countries'] ?? 'US' ) );
		ajcore_product_feeds_save_openai( array(
			'enabled'          => ! empty( $_POST['enabled'] ),
			'seller_name'      => sanitize_text_field( wp_unslash( $_POST['seller_name'] ?? '' ) ),
			'brand'            => sanitize_text_field( wp_unslash( $_POST['brand'] ?? '' ) ),
			'target_countries' => $countries,
			'store_country'    => sanitize_text_field( wp_unslash( $_POST['store_country'] ?? 'US' ) ),
			'format'           => sanitize_key( wp_unslash( $_POST['format'] ?? 'csv' ) ),
			'csv_slug'         => sanitize_text_field( wp_unslash( $_POST['csv_slug'] ?? '' ) ),
			'jsonl_slug'       => sanitize_text_field( wp_unslash( $_POST['jsonl_slug'] ?? '' ) ),
		) );
	}
	$errors = ajcore_product_feed_validation();
	set_transient( 'ajcore_product_feed_validation_' . get_current_user_id(), $errors ? $errors : array( __( 'Feed is valid.', 'ajforms' ) ), MINUTE_IN_SECONDS );
	wp_safe_redirect( add_query_arg( array( 'page' => 'ajforms-settings', 'section' => 'product-catalog', 'feed-' . $action => 1 ), admin_url( 'admin.php' ) ) );
	exit;
}
add_action( 'admin_init', 'ajcore_product_feed_admin_actions', 5 );

function ajcore_product_feed_save_selection_from_post() {
	$present  = isset( $_POST['portal_feed_present'] ) && is_array( $_POST['portal_feed_present'] ) ? array_map( 'sanitize_text_field', array_keys( wp_unslash( $_POST['portal_feed_present'] ) ) ) : array();
	$selected = isset( $_POST['portal_feed'] ) && is_array( $_POST['portal_feed'] ) ? array_map( 'sanitize_text_field', array_keys( wp_unslash( $_POST['portal_feed'] ) ) ) : array();
	if ( ! $present ) { return; }
	$settings = ajcore_product_feeds_get()['providers']['openai'];
	$settings['selected_prices'] = array_values( array_unique( array_merge( array_diff( $settings['selected_prices'], $present ), array_intersect( $selected, $present ) ) ) );
	ajcore_product_feeds_save_openai( $settings );
}

function ajcore_product_feed_render_settings() {
	$settings = ajcore_product_feeds_get()['providers']['openai'];
	$messages = get_transient( 'ajcore_product_feed_validation_' . get_current_user_id() );
	delete_transient( 'ajcore_product_feed_validation_' . get_current_user_id() );
	?>
	<details class="ajcp-feed-settings" <?php echo isset( $_GET['feed-save'] ) || isset( $_GET['feed-validate'] ) ? 'open' : ''; ?>>
		<summary><strong><?php esc_html_e( 'Product Feeds', 'ajforms' ); ?></strong> <span><?php echo esc_html( $settings['enabled'] ? __( 'OpenAI enabled', 'ajforms' ) : __( 'OpenAI disabled', 'ajforms' ) ); ?></span></summary>
		<?php if ( is_array( $messages ) ) : ?><div class="notice <?php echo in_array( __( 'Feed is valid.', 'ajforms' ), $messages, true ) ? 'notice-success' : 'notice-error'; ?> inline"><p><?php echo esc_html( implode( ' ', $messages ) ); ?></p></div><?php endif; ?>
		<form method="post" class="ajcp-feed-form">
			<?php wp_nonce_field( 'ajcore_save_product_feed', 'ajcore_product_feed_nonce' ); ?>
			<div><label><input type="checkbox" name="enabled" value="1" <?php checked( $settings['enabled'] ); ?>> <?php esc_html_e( 'Enable OpenAI product feed', 'ajforms' ); ?></label></div>
			<div><label><?php esc_html_e( 'Seller name', 'ajforms' ); ?><input type="text" name="seller_name" value="<?php echo esc_attr( $settings['seller_name'] ); ?>"></label></div>
			<div><label><?php esc_html_e( 'Brand', 'ajforms' ); ?><input type="text" name="brand" value="<?php echo esc_attr( $settings['brand'] ); ?>"></label></div>
			<div><label><?php esc_html_e( 'Target countries', 'ajforms' ); ?><input type="text" name="target_countries" value="<?php echo esc_attr( implode( ', ', $settings['target_countries'] ) ); ?>"></label></div>
			<div><label><?php esc_html_e( 'Store country', 'ajforms' ); ?><input type="text" name="store_country" maxlength="2" value="<?php echo esc_attr( $settings['store_country'] ); ?>"></label></div>
			<div><label><?php esc_html_e( 'Default format', 'ajforms' ); ?><select name="format"><option value="csv" <?php selected( $settings['format'], 'csv' ); ?>>CSV</option><option value="jsonl" <?php selected( $settings['format'], 'jsonl' ); ?>>JSONL</option></select></label></div>
			<div class="wide"><label><?php esc_html_e( 'CSV slug', 'ajforms' ); ?><input type="text" name="csv_slug" value="<?php echo esc_attr( $settings['csv_slug'] ); ?>"></label></div>
			<div class="wide"><label><?php esc_html_e( 'JSONL slug', 'ajforms' ); ?><input type="text" name="jsonl_slug" value="<?php echo esc_attr( $settings['jsonl_slug'] ); ?>"></label></div>
			<div class="wide ajcp-feed-actions">
				<button class="button button-primary" name="ajcore_product_feed_action" value="save"><?php esc_html_e( 'Save Feed Settings', 'ajforms' ); ?></button>
				<button class="button" name="ajcore_product_feed_action" value="validate"><?php esc_html_e( 'Validate Feed', 'ajforms' ); ?></button>
				<a class="button" target="_blank" href="<?php echo esc_url( add_query_arg( 'preview', 1, ajcore_product_feed_url( 'openai', $settings['format'] ) ) ); ?>"><?php esc_html_e( 'Preview Feed', 'ajforms' ); ?></a>
				<a class="button" href="<?php echo esc_url( add_query_arg( array( 'preview' => 1, 'download' => 1 ), ajcore_product_feed_url( 'openai', $settings['format'] ) ) ); ?>"><?php esc_html_e( 'Download Feed', 'ajforms' ); ?></a>
				<button type="button" class="button ajcore-copy-value" data-copy="<?php echo esc_attr( ajcore_product_feed_url( 'openai', $settings['format'] ) ); ?>"><?php esc_html_e( 'Copy Feed URL', 'ajforms' ); ?></button>
			</div>
		</form>
	</details>
	<style>.ajcp-feed-settings{margin:12px 0 16px;padding:12px 14px;border:1px solid #d5dbe3;border-radius:10px;background:#fff}.ajcp-feed-settings summary{cursor:pointer;display:flex;justify-content:space-between}.ajcp-feed-settings summary span{color:#64748b;font-weight:400}.ajcp-feed-form{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;margin-top:14px}.ajcp-feed-form label{display:grid;gap:4px}.ajcp-feed-form input[type=text],.ajcp-feed-form select{width:100%}.ajcp-feed-form .wide{grid-column:span 3}.ajcp-feed-actions{display:flex;gap:8px;flex-wrap:wrap}@media(max-width:782px){.ajcp-feed-form{grid-template-columns:1fr}.ajcp-feed-form .wide{grid-column:auto}}</style>
	<script>document.addEventListener('click',function(e){var b=e.target.closest('.ajcore-copy-value');if(!b){return;}navigator.clipboard.writeText(b.dataset.copy||'').then(function(){var t=b.textContent;b.textContent='<?php echo esc_js( __( 'Copied', 'ajforms' ) ); ?>';setTimeout(function(){b.textContent=t;},1200);});});</script>
	<?php
}
