<?php
/**
 * Handles responses from Helpscout.
 *
 * @package woo3pdHelpscout/Woo3pdHelpscout/api
 */

namespace Woo3pdHelpscout\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Woo3pdHelpscout\App;
use Woo3pdHelpscout\Api\Abstracts\AbstractAPI;
use Woo3pdHelpscout\Parser\Parse;
use Woo3pdHelpscout\Exceptions\QuietException;

use Woo3pdHelpscout\Vendor\HelpScout\Api\Webhooks\IncomingWebhook;
use Woo3pdHelpscout\Vendor\HelpScout\Api\Conversations\Threads\NoteThread;

/**
 * HelpscoutApi class.
 * 
 * @since 1.0.0
 * @version 1.0.2
 */
class Helpscout extends AbstractAPI {

	/**
	 * @var string
	 */
	protected $id = 'helpscout';

	/**
	 * Additional settings.
	 *
	 * @var array additional DB settings for this API.
	 */
	protected $extra_settings = array(
		'secret_key' => '',
	);

	/**
	 * Handle the webhook.
	 */
	public function handle_webhook() {
		// Verify the signature before doing anything else, so unsigned requests are rejected cheaply.
		$webhook = $this->get_payload();

		// Give HS itself some time to process customers first.
		sleep( 10 );

		$this->auto_refresh_token( array( $this, 'update_conversation' ), $webhook );
	}

	/**
	 * Verify the Help Scout webhook signature in constant time.
	 *
	 * @param  string $secret_key The webhook secret key.
	 * @throws \Exception If the secret is missing or the signature does not match.
	 */
	protected function verify_signature( $secret_key ) {

		// Without a secret, anyone could compute a valid signature (HMAC with an empty key).
		if ( '' === (string) $secret_key ) {
			throw new \Exception( 'Helpscout webhook rejected: no Webhook Secret Key is saved in Settings > Woo3pd HelpScout.' );
		}

		$body     = (string) file_get_contents( 'php://input' );
		$provided = isset( $_SERVER['HTTP_X_HELPSCOUT_SIGNATURE'] ) ? wp_unslash( $_SERVER['HTTP_X_HELPSCOUT_SIGNATURE'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared as an opaque string.
		$expected = base64_encode( hash_hmac( 'sha1', $body, $secret_key, true ) );

		if ( ! is_string( $provided ) || '' === $provided || ! hash_equals( $expected, $provided ) ) {
			throw new \Exception( 'Invalid Helpscout webhook signature. Check the Webhook Secret Key in Settings > Woo3pd HelpScout.' );
		}
	}

	/**
	 * Get the data from the Webhook.
	 *
	 * @return obj $webhook \Helpscout\API\Webhook
	 */
	public function get_payload() {

		$webhook = '';

		$secretKey = (string) $this->get_setting( 'secret_key' );

		$this->verify_signature( $secretKey );

		try {

			$webhook = IncomingWebhook::makeFromGlobals( $secretKey );

		} catch ( \Woo3pdHelpscout\Vendor\HelpScout\Api\Exception\InvalidSignatureException $e ) {

			throw new \Exception( 'Invalid Helpscout webhook signature. Check the Webhook Secret Key in Settings > Woo3pd HelpScout.' );
		}

		return $webhook;
	}

	/**
	 * Update existing conversation.
	 *
	 * @param  obj Woo3pdHelpscout\Vendor\HelpScout\Api\Webhooks\IncomingWebhook $webhook
	 */
	public function update_conversation( $webhook ) {

		// Authenticate with API.
		$client = $this->get_client();

		// Get conversation info from Helpscout Webhooks.
		$conversation    = $webhook->getConversation();
		$conversation_id = $conversation->getId();
		$mailbox_id      = $conversation->getMailboxId();   
		$customer        = $conversation->getCustomer();
		$payload         = $webhook->getDataObject();
		
		// Thread info from the webhook.
		$threads      = $payload->_embedded->threads;
		$first_thread = $threads[0];
		$thread_id    = $first_thread->id;
		$html         = $first_thread->body;

		// Get the original HTML source.
		try {
			$source = $client->threads()->getSource( $conversation_id, $thread_id );
			$html   = $source->getOriginal();
		} catch ( \Woo3pdHelpscout\Vendor\GuzzleHttp\Exception\ClientException $e ) {
			if ( 404 === $e->getResponse()->getStatusCode() ) {
					throw new QuietException( 'This is not a *new* ticket submission.' );
			}
		}

		if ( ! $html ) {
			throw new \Exception( 'Could not parse content from webhook.' );
		}

		$ticket_data = Parse::instance()->parse_woo_email( $html );

		/**
		 * Threads
		 */

		// System status as note.
		if ( ! empty( $ticket_data['status'] ) ) {
			$noteThread = new NoteThread();
			$noteThread->setText( '<pre>' . $ticket_data['status'] . '</pre>' );

			$client->threads()->create( $conversation_id, $noteThread );
		}

		// Reduce initial message to customer question.
		if ( ! empty( $ticket_data['description'] ) ) {
			$client->threads()->updateText( $conversation_id, $thread_id, $ticket_data['description'] );
		}

		/**
		 * Tags
		 */
		$tags = array( 'api' ); // Always set an api tag to identify something we parsed.

		// Add product name if found.
		if ( ! empty( $ticket_data['product_tag'] ) ) {
			$tags[] = $ticket_data['product_tag'];
		}

		if ( ! empty( $tags ) ) {
			$client->conversations()->updateTags( $conversation_id, $tags );
		}

		/**
		 * Custom Fields
		 */
		$customFields = $this->get_custom_fields( $mailbox_id, $ticket_data );

		if ( ! empty( $customFields ) ) {
			$client->conversations()->updateCustomFields( $conversation_id, $customFields );
		}
	}
}
