<?php
/**
 * PerfLocale WooCommerce addon: the settings subtab (admin only).
 *
 * Loaded only by PerfLocaleWooCommerce::render_settings_subtab().
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the WooCommerce settings subtab of PerfLocale → Settings → Integrations.
 */
final class PerfLocaleWooCommerceSettingsView {

	/**
	 * A rate as the input's value: the shortest text that reads back as the same float (not 14 digits).
	 *
	 * @param mixed $rate Synced or stored rate.
	 * @return string
	 */
	public static function rate_attr( mixed $rate ): string {
		return is_numeric( $rate ) ? (string) wp_json_encode( (float) $rate ) : '1';
	}

	/**
	 * The subtab content (see PerfLocaleWooCommerce::render_settings_subtab()).
	 *
	 * @param \PerfLocale\Settings $settings The plugin settings service.
	 * @return void
	 */
	public static function render( \PerfLocale\Settings $settings ): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			?>
			<tr>
				<td colspan="2">
					<div class="notice notice-warning inline" style="margin:8px 0;">
						<p><?php echo esc_html__( 'WooCommerce is not active. Install and activate WooCommerce to use these settings.', 'perflocale' ); ?></p>
					</div>
				</td>
			</tr>
			<?php
			return;
		}

		$email_translation = (bool) $settings->get( 'wc_email_translation', true );
		$sync_stock        = (bool) $settings->get( 'wc_sync_stock', true );
		$sync_prices       = (bool) $settings->get( 'wc_sync_prices', true );
		$sync_catalog      = (bool) $settings->get( 'wc_sync_catalog_terms', false );
		$currency_per_lang = (bool) $settings->get( 'wc_currency_per_lang', false );
		$wc_currencies     = (array) $settings->get( 'wc_currencies', [] );
		$auto_sync         = (bool) $settings->get( 'wc_exchange_rate_auto', false );
		$rate_provider     = (string) $settings->get( 'wc_exchange_rate_provider', '' );
		$rate_interval     = (string) $settings->get( 'wc_exchange_rate_interval', 'daily' );

		$lang_repo = new \PerfLocale\Database\Repository\LanguageRepository( \PerfLocale\Plugin::get_instance()->get( 'cache' ) );
		$all_langs = $lang_repo->get_active();

		$rate_sync = new \PerfLocale\WooCommerce\ExchangeRateSync( $settings );
		$providers = $rate_sync->get_providers();
		$intervals = \PerfLocale\WooCommerce\ExchangeRateSync::get_intervals();
		$last_sync = \PerfLocale\WooCommerce\ExchangeRateSync::get_last_sync();

		// Sync-now, create-pages and rate readonly wiring; addon-settings-conditional.js (enqueued by
		// SettingsPage) shows and hides the data-perflocale-show-if rows.
		wp_enqueue_script(
			'perflocale-wc-settings',
			PERFLOCALE_URL . 'assets/js/wc-settings.js',
			[],
			PERFLOCALE_VERSION,
			true
		);
		wp_localize_script(
			'perflocale-wc-settings',
			'perflocaleWcData',
			[
				'syncRatesNonce'    => wp_create_nonce( 'perflocale_sync_rates' ),
				'createPagesNonce'  => wp_create_nonce( 'perflocale_create_wc_pages' ),
				'i18nRatesUpdated'  => __( 'Rates updated.', 'perflocale' ),
				'i18nSyncFailed'    => __( 'Sync failed.', 'perflocale' ),
				'i18nNetworkError'  => __( 'Network error.', 'perflocale' ),
				'i18nCreatingPages' => __( 'Creating pages...', 'perflocale' ),
				'i18nFailed'        => __( 'Failed', 'perflocale' ),
				'i18nFailedDot'     => __( 'Failed.', 'perflocale' ),
				'i18nDone'          => __( 'Done', 'perflocale' ),
				'i18nNetworkErr'    => __( 'Network error', 'perflocale' ),
			]
		);

		?>

		<tr>
			<td colspan="2"><h3 style="margin:0 0 4px;"><?php echo esc_html__( 'Pages', 'perflocale' ); ?></h3></td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'WooCommerce Pages', 'perflocale' ); ?></th>
			<td>
				<p class="description" style="margin:0 0 8px;">
					<?php echo esc_html__( 'Create translation stubs for Cart, Checkout, My Account, and Shop pages in all active languages. Page titles will be translated using local WordPress translations first, then machine translation if enabled. Existing translations keep their slug, status and title.', 'perflocale' ); ?>
				</p>
				<div style="display:flex;align-items:center;gap:8px;">
					<button type="button" class="button" id="perflocale-create-wc-pages">
						<?php echo esc_html__( 'Create Page Translations', 'perflocale' ); ?>
					</button>
				</div>
				<div id="perflocale-wc-progress" style="display:none;margin-top:10px;max-width:420px;">
					<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:4px;">
						<span id="perflocale-wc-status" style="font-size:13px;color:#50575e;"><?php echo esc_html__( 'Creating pages...', 'perflocale' ); ?></span>
						<span id="perflocale-wc-percent" style="font-size:12px;color:#50575e;font-weight:500;"></span>
					</div>
					<div style="width:100%;height:8px;background:#e5e7eb;border-radius:4px;overflow:hidden;">
						<div id="perflocale-wc-bar" style="width:0;height:100%;background:#2271b1;border-radius:4px;transition:width 0.3s ease;"></div>
					</div>
				</div>
				<div id="perflocale-wc-pages-result" style="margin-top:8px;"></div>
			</td>
		</tr>

		<tr>
			<td colspan="2"><h3 style="margin:16px 0 4px;"><?php echo esc_html__( 'Products', 'perflocale' ); ?></h3></td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Inventory Sync', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="wc_sync_stock" value="1" <?php checked( $sync_stock ); ?>>
					<?php echo esc_html__( 'Sync stock, SKU, and pricing across all language variants', 'perflocale' ); ?>
				</label>
				<p class="description"><?php echo esc_html__( 'Keeps stock levels, SKU, GTIN, price, weight, and dimensions identical across all translations of the same product whenever WooCommerce saves it, whether the change comes from an order, the product editor, Quick Edit, the REST API, an import, or another plugin. Prevents over-selling when the same physical product exists in multiple languages.', 'perflocale' ); ?></p>
			</td>
		</tr>
		<?php \PerfLocale\WooCommerce\StockAlignScreen::render( $sync_stock ); ?>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Price Sync', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="wc_sync_prices" value="1" <?php checked( $sync_prices ); ?>>
					<?php echo esc_html__( 'Keep prices the same across all language variants', 'perflocale' ); ?>
				</label>
				<p class="description"><?php echo esc_html__( 'Included in Inventory Sync above. Disable only if you want language-specific base prices (unusual - typically handled via the currency table below).', 'perflocale' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Catalog Settings', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="wc_sync_catalog_terms" value="1" <?php checked( $sync_catalog ); ?>>
					<?php echo esc_html__( 'Keep catalog settings in step with the original', 'perflocale' ); ?>
				</label>
				<p class="description"><?php echo esc_html__( 'When you change the shipping class, brand, featured setting or catalog visibility of a product in your default language, the change is also made on its translations. When this is off, these settings are copied only when a translation is created.', 'perflocale' ); ?></p>
			</td>
		</tr>

		<tr>
			<td colspan="2"><h3 style="margin:16px 0 4px;"><?php echo esc_html__( 'Emails', 'perflocale' ); ?></h3></td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Order Email Language', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="wc_email_translation" value="1" <?php checked( $email_translation ); ?>>
					<?php echo esc_html__( 'Send order confirmation and status emails in the customer\'s language', 'perflocale' ); ?>
				</label>
				<p class="description"><?php echo esc_html__( 'The customer\'s language is detected when they place the order and stored with the order. All subsequent emails (processing, completed, refunded, etc.) are sent in that language.', 'perflocale' ); ?></p>
			</td>
		</tr>

		<tr>
			<td colspan="2"><h3 style="margin:16px 0 4px;"><?php echo esc_html__( 'Currency', 'perflocale' ); ?></h3></td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Per-Language Currency', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="wc_currency_per_lang" value="1" <?php checked( $currency_per_lang ); ?> id="perflocale-wc-currency-toggle">
					<?php echo esc_html__( 'Display prices in a different currency per language', 'perflocale' ); ?>
				</label>
				<p class="description">
					<?php echo esc_html__( 'Prices are converted on the fly using the exchange rate below, and checkout and orders are processed in the displayed (per-language) currency. Make sure your payment gateway accepts each currency you enable.', 'perflocale' ); ?>
					<a href="https://perflocale.com/docs/woocommerce/#per-language-currency" target="_blank" rel="noopener" style="margin-left:4px;"><?php echo esc_html__( 'WooCommerce multilingual setup', 'perflocale' ); ?> <span class="dashicons dashicons-external" style="font-size:11px;width:11px;height:11px;vertical-align:text-bottom;"></span></a>
				</p>
			</td>
		</tr>

		<tr id="perflocale-wc-currency-table" data-perflocale-show-if='{"wc_currency_per_lang":true}'
		<?php
		if ( ! $currency_per_lang ) {
			echo ' hidden'; }
		?>
		>
			<th scope="row"><?php echo esc_html__( 'Exchange Rates', 'perflocale' ); ?></th>
			<td>
				<?php if ( count( $all_langs ) <= 1 ) : ?>
					<p class="description" style="margin:0;">
						<?php
						printf(
							/* translators: %s: URL to the Languages admin page */
							esc_html__( 'Add a second language at %s to configure per-language exchange rates.', 'perflocale' ),
							'<a href="' . esc_url( admin_url( 'admin.php?page=perflocale-languages' ) ) . '">' . esc_html__( 'PerfLocale → Languages', 'perflocale' ) . '</a>'
						);
						?>
					</p>
				<?php else : ?>
				<p class="description" style="margin-bottom:8px;">
					<?php echo esc_html__( 'Set the currency code and exchange rate for each language. Prices are multiplied by the exchange rate.', 'perflocale' ); ?>
				</p>
				<table class="widefat fixed perflocale-mc-currency-table" style="max-width:900px;">
					<thead>
						<tr>
							<th style="width:20%;padding-left:8px;"><?php echo esc_html__( 'Language', 'perflocale' ); ?></th>
							<th style="width:12%;"><?php echo esc_html__( 'Currency', 'perflocale' ); ?></th>
							<th style="width:16%;"><?php echo esc_html__( 'Rate', 'perflocale' ); ?></th>
							<th style="width:24%;"><?php echo esc_html__( 'Display as', 'perflocale' ); ?></th>
							<th style="width:28%;"><?php echo esc_html__( 'Position', 'perflocale' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php
						$default_currency = (string) get_option( 'woocommerce_currency', 'USD' );
						// Auto-synced rates live in their own option, not in wc_currencies.
						$auto_rates = $auto_sync ? get_option( \PerfLocale\WooCommerce\ExchangeRateSync::RATES_OPTION, [] ) : [];
						$last_sync  = $auto_sync ? get_option( \PerfLocale\WooCommerce\ExchangeRateSync::LAST_SYNC_OPTION, [] ) : [];
						// The ECB's currencies; null for another provider (what it can price is unknown, so no warning).
						$prov_codes = $auto_sync && 'ecb' === $rate_provider && isset( $providers['ecb'] ) ? \PerfLocale\WooCommerce\EcbRates::CURRENCIES : null;

						foreach ( $all_langs as $lang ) :
							$flag  = \PerfLocale\Helper::get_flag_emoji( $lang );
							$saved = $wc_currencies[ $lang->slug ] ?? [];

							// An empty code field is the store currency, so its placeholder shows that, never a locale guess the save would not store.
							$curr_code = isset( $saved['currency_code'] ) && is_string( $saved['currency_code'] ) ? $saved['currency_code'] : '';
							$shown     = '' !== $curr_code ? $curr_code : $default_currency;
							// A manually pinned currency keeps its saved rate even with auto-sync on.
							$is_manual = (bool) ( $saved['manual_rate'] ?? false );
							$synced    = $auto_sync && ! $is_manual && '' !== $curr_code ? \PerfLocale\WooCommerce\MultiCurrency::synced_rate( $auto_rates, $last_sync, (string) $lang->slug, $curr_code, $default_currency ) : null;
							$rate      = $synced ?? ( '' !== $curr_code && is_array( $saved ) ? ( $saved['exchange_rate'] ?? 1.0 ) : null );
							$display  = $saved['display'] ?? 'symbol';
							$position = $saved['position'] ?? 'default';
							$prefix   = 'wc_currencies[' . esc_attr( $lang->slug ) . ']';
							$symbol   = function_exists( 'get_woocommerce_currency_symbol' ) ? get_woocommerce_currency_symbol( $shown ) : $shown;
							$no_rate  = null !== $prov_codes && ! $is_manual && $shown !== $default_currency && ! in_array( $shown, $prov_codes, true );
							?>
							<tr>
								<td style="padding-left:8px;"><?php echo esc_html( \PerfLocale\Admin\LanguageLabel::flagged( $lang ) ); ?></td>
								<td>
									<input type="text"
										name="<?php echo esc_attr( $prefix ); ?>[currency_code]"
										value="<?php echo esc_attr( $curr_code ); ?>"
										placeholder="<?php echo esc_attr( $default_currency ); ?>"
										maxlength="3"
										class="small-text"
										style="width:100%;text-transform:uppercase;">
								</td>
								<td>
									<input type="number"
										name="<?php echo esc_attr( $prefix ); ?>[exchange_rate]"
										value="<?php echo esc_attr( null === $rate ? '' : self::rate_attr( $rate ) ); ?>"
										min="0"
										step="any"
										class="small-text perflocale-rate-input"
										style="width:100%;"
										<?php
										if ( $auto_sync && ! $is_manual ) {
											echo 'readonly'; }
										?>
										>
									<label class="perflocale-mc-rate-note" style="display:block;">
										<input type="checkbox"
											name="<?php echo esc_attr( $prefix ); ?>[manual_rate]"
											value="1"
											<?php checked( $is_manual ); ?>>
										<?php echo esc_html__( 'Manual (do not auto-sync)', 'perflocale' ); ?>
									</label>
									<?php if ( $no_rate ) : ?>
										<span class="description perflocale-mc-rate-note perflocale-mc-no-rate" style="display:block;color:#b32d2e;">
											<?php
											/* translators: 1: exchange rate provider name, 2: currency code. */
											echo esc_html( sprintf( __( '%1$s has no rate for %2$s. Enter a rate and tick Manual, or choose another currency.', 'perflocale' ), $providers['ecb']['name'], $shown ) );
											?>
										</span>
									<?php endif; ?>
									<?php if ( $auto_sync && ! $is_manual ) : ?>
										<span class="description perflocale-mc-rate-note">
											<?php echo esc_html__( 'Auto-synced', 'perflocale' ); ?>
										</span>
									<?php endif; ?>
								</td>
								<td>
									<select name="<?php echo esc_attr( $prefix ); ?>[display]" style="width:100%;">
										<option value="symbol" <?php selected( $display, 'symbol' ); ?>><?php /* translators: %s: currency symbol */ printf( esc_html__( 'Symbol (%s)', 'perflocale' ), esc_html( $symbol ) ); ?></option>
										<option value="code" <?php selected( $display, 'code' ); ?>><?php /* translators: %s: currency code */ printf( esc_html__( 'Code (%s)', 'perflocale' ), esc_html( $shown ) ); ?></option>
									</select>
								</td>
								<td>
									<select name="<?php echo esc_attr( $prefix ); ?>[position]" style="width:100%;">
										<option value="default" <?php selected( $position, 'default' ); ?>><?php echo esc_html__( 'Default (WC setting)', 'perflocale' ); ?></option>
										<option value="left" <?php selected( $position, 'left' ); ?>><?php echo esc_html( $symbol . '10' ); ?></option>
										<option value="left_space" <?php selected( $position, 'left_space' ); ?>><?php echo esc_html( $symbol . ' 10' ); ?></option>
										<option value="right" <?php selected( $position, 'right' ); ?>><?php echo esc_html( '10' . $symbol ); ?></option>
										<option value="right_space" <?php selected( $position, 'right_space' ); ?>><?php echo esc_html( '10 ' . $symbol ); ?></option>
									</select>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<p class="description" style="margin-top:6px;">
					<?php
					printf(
						/* translators: %s: default WooCommerce currency */
						esc_html__( 'Your store currency is %1$s. To sell a language in it, enter %1$s as its currency. For another currency, enter its exchange rate; to use a rate of 1, tick Manual.', 'perflocale' ),
						'<strong>' . esc_html( $default_currency ) . '</strong>'
					);
					?>
				</p>
				<?php endif; // count > 1 ?>
			</td>
		</tr>

		<tr id="perflocale-wc-auto-sync-section" data-perflocale-show-if='{"wc_currency_per_lang":true}'
		<?php
		if ( ! $currency_per_lang ) {
			echo ' hidden'; }
		?>
		>
			<th scope="row"><?php echo esc_html__( 'Auto-Sync Rates', 'perflocale' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="wc_exchange_rate_auto" value="1" <?php checked( $auto_sync ); ?> id="perflocale-auto-sync-toggle">
					<?php echo esc_html__( 'Automatically fetch exchange rates from a live API', 'perflocale' ); ?>
				</label>
				<p class="description"><?php echo esc_html__( 'When enabled, exchange rates are updated automatically on the schedule below. Manual rate fields become read-only.', 'perflocale' ); ?></p>
			</td>
		</tr>

		<tr id="perflocale-wc-sync-provider" data-perflocale-show-if='{"op":"AND","rules":[{"wc_currency_per_lang":true},{"wc_exchange_rate_auto":true}]}'
		<?php
		if ( ! $currency_per_lang || ! $auto_sync ) {
			echo ' hidden'; }
		?>
		>
			<th scope="row"><?php echo esc_html__( 'Rate Provider', 'perflocale' ); ?></th>
			<td>
				<?php if ( empty( $providers ) ) : ?>
					<p class="description" style="margin-top:0;">
						<?php echo esc_html__( 'No exchange-rate provider is registered. PerfLocale does not bundle one, so no request is made to any rate service unless your site arranges it.', 'perflocale' ); ?>
					</p>
				<?php else : ?>
					<select name="wc_exchange_rate_provider" id="perflocale-rate-provider">
						<?php
						// A stored id no provider registers keeps its own option, so saving unchanged keeps it.
						if ( '' !== $rate_provider && ! isset( $providers[ $rate_provider ] ) ) :
							?>
							<option value="<?php echo esc_attr( $rate_provider ); ?>" selected="selected">
								<?php
								/* translators: %s: provider id stored in the settings. */
								echo esc_html( sprintf( __( '%s (not registered)', 'perflocale' ), $rate_provider ) );
								?>
							</option>
						<?php endif; ?>
						<option value="" <?php selected( $rate_provider, '' ); ?> data-needs-key="0" data-key-setting=""><?php echo esc_html__( 'None', 'perflocale' ); ?></option>
						<?php foreach ( $providers as $pid => $prov ) : ?>
							<option value="<?php echo esc_attr( $pid ); ?>" <?php selected( $rate_provider, $pid ); ?>
								data-needs-key="<?php echo esc_attr( ! empty( $prov['needs_key'] ) ? '1' : '0' ); ?>"
								data-key-setting="<?php echo esc_attr( $prov['key_setting'] ?? '' ); ?>">
								<?php echo esc_html( (string) ( $prov['name'] ?? $pid ) ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				<?php endif; ?>
				<p class="description" style="margin-top:6px;">
					<?php echo esc_html__( 'The European Central Bank needs no key: it publishes reference rates for about 30 currencies once per working day; a currency it does not publish needs a manual rate.', 'perflocale' ); ?>
					<br>
					<?php echo esc_html__( 'Register a rate provider with the perflocale/woocommerce/exchange_rate_providers filter, or supply rates directly from perflocale/woocommerce/exchange_rates_fetched.', 'perflocale' ); ?>
					<br>
					<a href="https://perflocale.com/docs/exchange-rates/#sync-intervals" target="_blank" rel="noopener"><?php echo esc_html__( 'Exchange rate providers docs', 'perflocale' ); ?> <span class="dashicons dashicons-external" style="font-size:11px;width:11px;height:11px;vertical-align:text-bottom;"></span></a>
				</p>
			</td>
		</tr>

		<tr id="perflocale-wc-sync-interval" data-perflocale-show-if='{"op":"AND","rules":[{"wc_currency_per_lang":true},{"wc_exchange_rate_auto":true}]}'
		<?php
		if ( ! $currency_per_lang || ! $auto_sync ) {
			echo ' hidden'; }
		?>
		>
			<th scope="row"><?php echo esc_html__( 'Sync Interval', 'perflocale' ); ?></th>
			<td>
				<select name="wc_exchange_rate_interval">
					<?php foreach ( $intervals as $ikey => $ilabel ) : ?>
						<option value="<?php echo esc_attr( $ikey ); ?>" <?php selected( $rate_interval, $ikey ); ?>>
							<?php echo esc_html( $ilabel ); ?>
						</option>
					<?php endforeach; ?>
				</select>
				<p class="description"><?php echo esc_html__( 'Choose based on your API plan limits. Free tiers typically allow 1,000-1,500 requests per month.', 'perflocale' ); ?></p>
			</td>
		</tr>

		<?php
		// No API-key fields: the built-in ECB source needs none.
		$key_fields = [];

		foreach ( $key_fields as $field_key => $field ) :
			$is_visible      = $currency_per_lang && $auto_sync && $rate_provider === $field['provider'];
			$override_source = $settings->get_override_source( $field_key );
			$is_overridden   = $override_source !== null;
			$stored_val      = $is_overridden ? '' : (string) $settings->get( $field_key, '' );
			$show_if_json    = \PerfLocale\Admin\Assets::attr_json(
				[
					'op'    => 'AND',
					'rules' => [
						[ 'wc_currency_per_lang' => true ],
						[ 'wc_exchange_rate_auto' => true ],
						[ 'wc_exchange_rate_provider' => $field['provider'] ],
					],
				]
			);
			?>
		<tr class="perflocale-api-key-row" data-provider="<?php echo esc_attr( $field['provider'] ); ?>" data-perflocale-show-if="<?php echo esc_attr( (string) $show_if_json ); ?>" 
			<?php
			if ( ! $is_visible ) {
				echo 'hidden'; }
			?>
		>
			<th scope="row"><?php echo esc_html( $field['label'] ); ?></th>
			<td>
				<?php if ( $is_overridden ) : ?>
					<code><?php echo esc_html( $field['constant'] ); ?></code>
					<span class="description">
						<?php
						echo esc_html(
							match ( $override_source ) {
							'env'       => __( 'Defined in environment variable', 'perflocale' ),
							'connector' => __( 'Provided by WordPress Connectors API', 'perflocale' ),
							default     => __( 'Defined in wp-config.php', 'perflocale' ),
							}
						);
						?>
					</span>
				<?php else : ?>
					<input type="password"
						name="<?php echo esc_attr( $field_key ); ?>"
						value="<?php echo esc_attr( $stored_val ); ?>"
						class="regular-text"
						autocomplete="off">
					<p class="description">
						<?php
						printf(
							/* translators: %s: PHP constant or environment variable name (same name used for both). */
							esc_html__( 'Can also be set as the %s environment variable or PHP constant for security.', 'perflocale' ),
							'<code>' . esc_html( $field['constant'] ) . '</code>'
						);
						?>
					</p>
				<?php endif; ?>
			</td>
		</tr>
		<?php endforeach; ?>

		<tr id="perflocale-wc-sync-status" data-perflocale-show-if='{"op":"AND","rules":[{"wc_currency_per_lang":true},{"wc_exchange_rate_auto":true}]}'
		<?php
		if ( ! $currency_per_lang || ! $auto_sync ) {
			echo ' hidden'; }
		?>
		>
			<th scope="row"><?php echo esc_html__( 'Sync Status', 'perflocale' ); ?></th>
			<td>
				<p id="perflocale-last-sync-info">
					<?php if ( ! empty( $last_sync['timestamp'] ) ) : ?>
						<?php
						$provider_name = $providers[ $last_sync['provider'] ?? '' ]['name'] ?? ( $last_sync['provider'] ?? '' );
						printf(
							/* translators: 1: date/time, 2: provider name */
							esc_html__( 'Last synced: %1$s via %2$s', 'perflocale' ),
							'<strong>' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $last_sync['timestamp'] ) ) . '</strong>',
							esc_html( $provider_name )
						);
						?>
					<?php else : ?>
						<?php echo esc_html__( 'No sync performed yet.', 'perflocale' ); ?>
					<?php endif; ?>
				</p>
				<button type="button" class="button" id="perflocale-sync-now" style="margin-top:4px;vertical-align:middle;">
					<?php echo esc_html__( 'Sync Now', 'perflocale' ); ?>
				</button>
				<span id="perflocale-sync-result" style="margin-left:4px;vertical-align:middle;margin-top:4px;display:inline-block;"></span>
				<span id="perflocale-sync-spinner" class="spinner" style="float:none;vertical-align:middle;margin-top:4px;"></span>
			</td>
		</tr>

		<?php
	}
}
