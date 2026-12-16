<?php
/**
 * Handles responses from API.
 *
 * @package Woo3pdHelpscout/API/Abstracts
 */
namespace Woo3pdHelpscout\Api\Abstracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Woo3pdHelpscout\App;
use Woo3pdHelpscout\Singleton;
use Woo3pdHelpscout\Vendor\HelpScout\Api\ApiClientFactory;
use Woo3pdHelpscout\Vendor\HelpScout\Api\Mailboxes\MailboxRequest;
use Woo3pdHelpscout\Vendor\HelpScout\Api\Conversations\CustomField;

/**
 * API class.
 * 
 * @since 1.0.0
 * @version 1.1.1
 */
abstract class AbstractAPI {

	use Singleton;

	/**
	 * @var obj Woo3pdHelpscout\Vendor\HelpScout\Api\ApiClient
	 */
	protected $client;

	/**
	 * The data parsed fom the Woo email.
	 * The translated values need to match the custom fields set up in HelpScout.
	 *
	 * @var array
	 */
	protected $customFields = array(
		'customerName'        => '',
		'website'             => '',
		'subscriptionStarted' => '',
		'subscriptionEnds'    => '',
		'wcVersion'           => '',
		'plugin_version'      => '',
		'phpVersion'          => '',
		'wpdotcom'            => '',
	);

	/**
	 * Combined API-specific settings.
	 *
	 * @var array the settings for this API.
	 */
	protected $settings = array();

	/**
	 * Extra API-specific settings.
	 *
	 * @var array the DB settings for this API.
	 */
	protected $extra_settings = array();

	/**
	 * Default settings.
	 *
	 * @var array the default settings for this API.
	 */
	protected $default_settings = array();

	/**
	 * @var string
	 */
	protected $id = '';

	/**
	 * constructor
	 */
	public function __construct() {
		$this->default_settings = array_merge( $this->default_settings, $this->extra_settings );
	}

	/**
	 * Get the id for this API.
	 *
	 * @return string
	 */
	public function get_id() {
		return $this->id;
	}

	/**
	 * Get the support email's HTML. - Must be extended by each API.
	 *
	 * @return string
	 */
	public function get_payload() {
		return '';
	}

	/**
	 * Handle the webhook. - Must be extended by each API.
	 *
	 * @return  string $html
	 */
	public function handle_webhook() {
		return false;
	}

	/**
	 * Get the URL this API should send webhooks to.
	 *
	 * @return string
	 */
	public function get_webhook_url() {
		return add_query_arg( array( App::ENDPOINT => $this->id ), site_url() );
	}

	/*
	-----------------------------------------------------------------------------------*/
	/*
	HelpScout Client Functions */
	/*-----------------------------------------------------------------------------------*/

	/**
	 * Authenticate with the Helpscout API.
	 */
	public function get_client() {

		// Initialize API Client
		if ( empty( $this->client ) ) {

			$appId       = App::instance()->get_setting( 'client_id' );
			$appSecret   = App::instance()->get_setting( 'client_secret' );
			$accessToken = App::instance()->get_setting( 'token' );

			if ( $appId && $appSecret ) {
				$this->client = ApiClientFactory::createClient();
				$this->client = $this->client->useClientCredentials( $appId, $appSecret );
			} else {
				throw new \Exception( 'No tokens saved in settings.' );
			}

			if ( $this->client && $accessToken ) {
				$this->client->setAccessToken( $accessToken );
			}
		}

		return $this->client;
	}


	/**
	 * Auto-refresh the Token if needed.
	 *
	 * @param  string $callback - the function/method to reattempt.
	 * @param  string $param - The parameter to relay to the callback method.
	 * @throws  \Woo3pdHelpscout\Vendor\HelpScout\Api\Exception\AuthenticationException $e
	 */
	public function auto_refresh_token( $callback, $param ) {

		$retry = false;

		do {

			try {

				call_user_func( $callback, $param );

			} catch ( \Woo3pdHelpscout\Vendor\HelpScout\Api\Exception\AuthenticationException $e ) {

				// We've retried this and it's still not working.
				if ( $retry ) {
					$retry = false;
					throw new \Exception( $e->getMessage() );
					// Refresh and retry this one time.
				} else {
					$this->refresh_token();
					$retry = true;
				}
			} catch ( \Woo3pdHelpscout\Vendor\HelpScout\Api\Exception\ValidationErrorException $e ) {

				$error = $e->getError();

				// Something is janky with the API.
				$message  = $error->getMessage() . "\n";
				$message .= 'logRef: ' . $error->getLogRef() . "\n";

				$errors   = $error->getErrors();
				$message .= "errors : \n";

				foreach ( $errors as $err ) {
					$message .= ' | ' . $err->getPath() . ': ' . $err->getMessage() . "\n";
				}
				
				throw new \Exception( $message );

			}
		} while ( $retry );
	}

	/**
	 * Refresh the token.
	 */
	public function refresh_token() {
		$accessToken = $this->get_client()->getAuthenticator()->fetchAccessAndRefreshToken()->accessToken();
		App::instance()->set_settings( array( 'token' => $accessToken ) );
	}

	/*
	-----------------------------------------------------------------------------------*/
	/*
	HelpScout Custom fields Functions */
	/*-----------------------------------------------------------------------------------*/

	/**
	 * Get custom fields translated.
	 *
	 * @return array
	 */
	private function get_translated_custom_fields() {

		$locale = function_exists( 'get_user_locale' ) ? get_user_locale() : get_locale();

		//delete_transient( 'woo3pd_helpscout_translated_custom_fields-' . $locale );

		$fields = get_transient( 'woo3pd_helpscout_translated_custom_fields-' . $locale );

		if ( false === $fields ) {

			$fields = array(
				'customer_name'        => __( 'Customer Name', 'woo3pdhelpscout' ),
				'website'              => __( 'Website', 'woo3pdhelpscout' ),
				'subscription_started' => __( 'Subscription Started', 'woo3pdhelpscout' ),
				'subscription_ends'    => __( 'Subscription Ends', 'woo3pdhelpscout' ),
				'wc_version'           => __( 'WC Version', 'woo3pdhelpscout' ),
				'version'              => __( 'Version', 'woo3pdhelpscout' ),
				'php_version'          => __( 'PHP Version', 'woo3pdhelpscout' ),
				'connected'            => __( 'Connected to WooCommerce.com', 'woo3pdhelpscout' ),
				'wpdotcom'             => __( 'Hosted at WordPress.com', 'woo3pdhelpscout' ),
			);

			set_transient( 'woo3pd_helpscout_translated_custom_fields-' . $locale, $fields, 24 * HOUR_IN_SECONDS );

		}

		return $fields;
	}

	/**
	 * Get custom fields for a particular Mailbox.
	 *
	 * @param  string $mailbox_id
	 * @param  array $ticket_data
	 * @return []CustomField
	 */
	protected function get_custom_fields( $mailbox_id, $ticket_data ) {

		$custom_fields = array();

		// If there was no discernable product tag, we probably don't have a new form submission so unlikely to get much out of the custom field info.
		if ( ! empty( $ticket_data['product_tag'] ) ) {

			$request = ( new MailboxRequest() )->withFields();

			$mailbox        = $this->get_client()->mailboxes()->get( intval( $mailbox_id ), $request );
			$mailbox_fields = $mailbox->getFields();

			if ( ! empty( $mailbox_fields ) && ! empty( $this->get_translated_custom_fields() ) ) {

				foreach ( $mailbox_fields as $field ) {

					$key = array_search( $field->getName(), $this->get_translated_custom_fields() );

					if ( false !== $key && isset( $ticket_data[ $key ] ) ) {
						$custom_field = new CustomField();
						$custom_field->setId( $field->getId() );
						$custom_field->setValue( $ticket_data[ $key ] );
						$custom_fields[] = $custom_field;
					}
				}
			}

		}

		return $custom_fields;
	}

	/*
	-----------------------------------------------------------------------------------*/
	/*
	Settings Functions */
	/*-----------------------------------------------------------------------------------*/

	/**
	 * Get default settings.
	 *
	 * @return  array
	 */
	public function get_default_settings() {
		return $this->default_settings;
	}

	/**
	 * Get settings from the DB.
	 *
	 * @return  array
	 */
	public function get_settings() {

		if ( empty( $this->settings ) ) {
			$settings       = App::instance()->get_settings();
			$settings       = isset( $settings[ $this->id ] ) ? $settings[ $this->id ] : array();
			$this->settings = array_merge( $this->get_default_settings(), $settings );
		}

		return $this->settings;
	}

	/**
	 * Get a setting from the DB.
	 *
	 * @return  string
	 */
	public function get_setting( $setting = '' ) {
		$settings = $this->get_settings();
		return isset( $settings[ $setting ] ) ? $settings[ $setting ] : false;
	}

	/**
	 * Update a setting in the DB.
	 *
	 * @param array key => value
	 */
	public function set_settings( $settings = array() ) {

		$result = false;

		if ( ! empty( $settings ) && is_array( $settings ) ) {
			$new_settings   = array_intersect_key( $settings, $this->get_default_settings() );
			$this->settings = array_merge( $this->get_settings(), $new_settings );
			$result         = App::instance()->set_settings( array( $this->id => $this->settings ) );
		}

		return $result;
	}
}
