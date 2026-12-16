<?php
/**
 * Handles webhook from SendGrid API.
 *
 * @package woo3pdHelpscout/api
 */

namespace Woo3pdHelpscout\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Woo3pdHelpscout\App;
use Woo3pdHelpscout\Api\Abstracts\AbstractAPI;
use Woo3pdHelpscout\Parser\Parse;

use Woo3pdHelpscout\Vendor\HelpScout\Api\Conversations\Conversation;
use Woo3pdHelpscout\Vendor\HelpScout\Api\Conversations\Threads\Attachments\Attachment;
use Woo3pdHelpscout\Vendor\HelpScout\Api\Conversations\Threads\NoteThread;
use Woo3pdHelpscout\Vendor\HelpScout\Api\Conversations\Threads\CustomerThread;
use Woo3pdHelpscout\Vendor\HelpScout\Api\Customers\Customer;
use Woo3pdHelpscout\Vendor\HelpScout\Api\Tags\Tag;
use Woo3pdHelpscout\Vendor\HelpScout\Api\Entity\Collection;

/**
 * HelpscoutApi class.
 */
class Sendgrid extends AbstractAPI {

	/**
	 * @var string
	 */
	protected $id = 'sendgrid';

	/**
	 * Largest attachment we pass on to Help Scout, in bytes (Help Scout's limit is 10MB).
	 *
	 * @var int
	 */
	const MAX_ATTACHMENT_SIZE = 10485760;

	/**
	 * Additional settings.
	 *
	 * @var array additional DB settings for this API.
	 */
	protected $extra_settings = array(
		'webhook_secret' => '',
	);

	/**
	 * Get the shared secret SendGrid must send with each webhook request.
	 * Generates and saves one if none exists yet.
	 *
	 * @return string
	 */
	public function get_webhook_secret() {
		$secret = $this->get_setting( 'webhook_secret' );

		if ( ! $secret ) {
			$secret = wp_generate_password( 32, false );
			$this->set_settings( array( 'webhook_secret' => $secret ) );
		}

		return $secret;
	}

	/**
	 * Get the webhook URL, including the shared secret.
	 *
	 * @return string
	 */
	public function get_webhook_url() {
		return add_query_arg( 'secret', $this->get_webhook_secret(), parent::get_webhook_url() );
	}

	/**
	 * Verify the request carries the shared secret.
	 *
	 * @throws \Exception
	 */
	protected function verify_webhook() {
		$secret   = $this->get_setting( 'webhook_secret' );
		$provided = isset( $_GET['secret'] ) ? sanitize_text_field( wp_unslash( $_GET['secret'] ) ) : '';

		if ( ! $secret || ! hash_equals( $secret, $provided ) ) {
			throw new \Exception( 'Invalid SendGrid webhook secret. Copy the webhook URL from Settings > Woo3pd HelpScout into your SendGrid Inbound Parse settings.' );
		}
	}

	/**
	 * Get the webhook payload.
	 *
	 * @return  array - the $_POSTed data.
	 */
	public function get_payload() {

		$payload = array();

		$payload_json = @file_get_contents('php://input');
		
		if ( !empty($payload_json ) ) {
			$payload = json_decode($payload_json, true);
		} elseif ( ! empty( $_POST ) ) {
			$payload = $_POST;
		}

		return $payload;
	}

	/**
	 * Build Help Scout attachments from the files SendGrid Inbound Parse uploads.
	 *
	 * SendGrid posts multipart/form-data with an `attachment-info` JSON map keyed by
	 * form field name (attachment1, attachment2...), and the files themselves in $_FILES.
	 *
	 * @param  array $payload The webhook payload.
	 * @return Attachment[]
	 */
	protected function get_uploaded_attachments( $payload ) {

		$attachments = array();

		if ( empty( $payload['attachments'] ) || empty( $payload['attachment-info'] ) ) {
			return $attachments;
		}

		$info = is_array( $payload['attachment-info'] ) ? $payload['attachment-info'] : json_decode( wp_unslash( $payload['attachment-info'] ), true );

		if ( ! is_array( $info ) ) {
			return $attachments;
		}

		foreach ( $info as $field => $meta ) {

			// Only accept attachmentN keys pointing at a genuine upload from this request.
			if ( ! is_string( $field ) || ! preg_match( '/^attachment\d+$/', $field ) || empty( $_FILES[ $field ]['tmp_name'] ) ) {
				continue;
			}

			$file = $_FILES[ $field ]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated below.

			if ( ! empty( $file['error'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
				continue;
			}

			$size = (int) filesize( $file['tmp_name'] );

			if ( $size <= 0 || $size > self::MAX_ATTACHMENT_SIZE ) {
				App::instance()->log( sprintf( 'Skipped SendGrid attachment %s: size %d bytes.', $field, $size ), 'info' );
				continue;
			}

			$contents = file_get_contents( $file['tmp_name'] );

			if ( false === $contents ) {
				continue;
			}

			$filename = is_array( $meta ) && ! empty( $meta['filename'] ) ? $meta['filename'] : ( ! empty( $file['name'] ) ? $file['name'] : $field );
			$filename = sanitize_file_name( wp_unslash( (string) $filename ) );

			// Detect the type from the content rather than trusting the sender.
			$mime_type = function_exists( 'mime_content_type' ) ? mime_content_type( $file['tmp_name'] ) : false;
			if ( ! $mime_type ) {
				$mime_type = 'application/octet-stream';
			}

			$attachment = new Attachment();
			$attachment->setFilename( $filename );
			$attachment->setMimeType( $mime_type );
			$attachment->setData( base64_encode( $contents ) );

			$attachments[] = $attachment;
		}

		return $attachments;
	}

	/**
	 * Handle the webhook.
	 */
	public function handle_webhook() {
		$this->verify_webhook();
		$payload = $this->get_payload();
		$this->auto_refresh_token( array( $this, 'new_conversation' ), $payload );
	}

	/**
	 * Create a new conversation.
	 *
	 * @param  array $payload - The original data.
	 */
	public function new_conversation( $payload ) {

		$client     = $this->get_client();
		$mailbox_id = intval( App::instance()->get_setting( 'mailbox_id' ) );

		if ( ! $mailbox_id ) {
			throw new \Exception( 'Missing mailbox id' );
		}

		if ( empty( $payload['html'] ) && empty( $payload['text'] ) ) {
			throw new \Exception( 'Missing email message content' );
		}

		$parsed_customer = Parse::instance()->parseEmailAddress($payload['from']);

		// Build basic ticket variables from email.
		$customer_first = $parsed_customer['first'];
		$customer_last  = $parsed_customer['last'];
		$customer_email = $parsed_customer['email'];

		$ticket_subject = isset( $payload['subject'] ) ? $payload['subject'] : '';
		$ticket_message = isset( $payload['html'] ) ? $payload['html'] : '';

		// Fallback to non-html message.
		if ( ! $ticket_message ) {
			$ticket_message = isset( $payload['text'] ) ? $payload['text'] : '';
		}

		$ticket_data = Parse::instance()->parse_woo_email( $ticket_message );

		// Update variables if we can parse anything out of the ticket.
		if ( ! empty( $ticket_data['customer']['first_name'] ) ) {
			$customer_first = substr( $ticket_data['customer']['first_name'], 0, 40 );
		}

		if ( ! empty( $ticket_data['customer']['last_name'] ) ) {
			$customer_last = substr( $ticket_data['customer']['last_name'], 0, 40 );
		}

		if ( ! empty( $ticket_data['customer']['email'] ) ) {
			$customer_email = $ticket_data['customer']['email'];
		}

		/**
		 * Customer
		 */
		$customer = new Customer();

		$customer->setFirstName( $customer_first );
		$customer->setLastName( $customer_last );
		$customer->addEmail( $customer_email, 'work' );

		/**
		 * Threads
		 */
		$threads = array();

		// System status as note.
		if ( ! empty( $ticket_data['status'] ) ) {
			$noteThread = new NoteThread();
			$noteThread->setText( '<pre>' . $ticket_data['status'] . '</pre>' );
			$threads[] = $noteThread;
		}

		// Customer question to separate thread.
		if ( ! empty( $ticket_data['description'] ) ) {
			$ticket_message = $ticket_data['description'];
		}

		$customerThread = new CustomerThread();
		$customerThread->setCustomer( $customer );
		$customerThread->setText( $ticket_message );

		foreach ( $this->get_uploaded_attachments( $payload ) as $attachment ) {
			$customerThread->addAttachment( $attachment );
		}

		$threads[] = $customerThread;

		/**
		 * Tags
		 */
		$tags = array();

		$apiTag = new Tag();
		$apiTag->setName( 'api' ); // Always set an api tag to identify something we parsed.

		$tags[] = $apiTag;

		if ( ! empty( $ticket_data['product_tag'] ) ) {
			$productTag = new Tag();
			$productTag->setName( $ticket_data['product_tag'] );
			
			$tags[] = $productTag;
		}

		/**
		 * Custom Fields
		 */
		$customFields = $this->get_custom_fields( $mailbox_id, $ticket_data );

		/**
		 * Build the new conversation.
		 */
		$conversation = new Conversation();
		$conversation->setSubject( $ticket_subject );
		$conversation->setStatus( 'active' );
		$conversation->setType( 'email' );
		$conversation->setMailboxId( $mailbox_id );
		$conversation->setCustomer( $customer );

		if ( ! empty( $threads ) ) {
			$conversation->setThreads( new Collection( $threads ) );
		}
		
		if ( ! empty( $tags ) ) {
			$conversation->setTags( new Collection( $tags ) );
		}
		
		if ( ! empty( $customFields ) ) {
			$conversation->setCustomFields( new Collection( $customFields ) );
		}

		// Create the new conversation.
		$new_conversation_id = $client->conversations()->create( $conversation );
	}
}
