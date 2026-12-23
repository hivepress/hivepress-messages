<?php
/**
 * Message component.
 *
 * @package HivePress\Components
 */

namespace HivePress\Components;

use HivePress\Helpers as hp;
use HivePress\Models;
use HivePress\Blocks;
use HivePress\Emails;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Message component class.
 *
 * @class Message
 */
final class Message extends Component {

	/**
	 * Class constructor.
	 *
	 * @param array $args Component arguments.
	 */
	public function __construct( $args = [] ) {

		// Validate message.
		add_filter( 'hivepress/v1/models/message/errors', [ $this, 'validate_message' ], 10, 2 );

		// Allow message attachment.
		add_filter( 'option_hp_message_allow_attachment', [ $this, 'allow_message_attachment' ] );

		if ( get_option( 'hp_message_allow_attachment' ) ) {

			// Add message fields.
			add_filter( 'hivepress/v1/models/message', [ $this, 'add_message_fields' ] );
			add_filter( 'hivepress/v1/forms/message_send', [ $this, 'add_message_fields' ] );
		}

		if ( get_option( 'hp_message_enable_storage' ) ) {

			// Delete messages.
			add_action( 'hivepress/v1/events/hourly', [ $this, 'delete_old_messages' ] );
			add_action( 'hivepress/v1/models/user/delete', [ $this, 'delete_user_messages' ] );

			// Clear message cache.
			add_action( 'hivepress/v1/models/message/create', [ $this, 'clear_message_cache' ], 10, 2 );
			add_action( 'hivepress/v1/models/message/update', [ $this, 'clear_message_cache' ], 10, 2 );
			add_action( 'hivepress/v1/models/message/delete', [ $this, 'clear_message_cache' ], 10, 2 );

			// Notify recipient.
			add_action( 'hivepress/v1/models/message/notify', [ $this, 'notify_recipient' ], 10, 2 );
		}

		if ( ! is_admin() ) {

			// Set request context.
			add_action( 'init', [ $this, 'set_request_context' ], 100 );

			// Alter account menu.
			add_filter( 'hivepress/v1/menus/user_account', [ $this, 'alter_account_menu' ] );

			// Alter templates.
			add_filter( 'hivepress/v1/templates/messages_view_page/blocks', [ $this, 'alter_messages_view_blocks' ], 10, 2 );

			add_filter( 'hivepress/v1/templates/message_view_block/blocks', [ $this, 'alter_message_view_blocks' ], 10, 2 );
			add_filter( 'hivepress/v1/templates/message_thread_block/blocks', [ $this, 'alter_message_view_blocks' ], 10, 2 );

			add_filter( 'hivepress/v1/templates/listing_view_block', [ $this, 'alter_listing_view_block' ] );
			add_filter( 'hivepress/v1/templates/listing_view_page', [ $this, 'alter_listing_view_page' ] );

			add_filter( 'hivepress/v1/templates/vendor_view_block', [ $this, 'alter_vendor_view_block' ] );
			add_filter( 'hivepress/v1/templates/vendor_view_page', [ $this, 'alter_vendor_view_page' ] );

			add_filter( 'hivepress/v1/templates/user_view_block', [ $this, 'alter_user_view_block' ] );
			add_filter( 'hivepress/v1/templates/user_view_page', [ $this, 'alter_user_view_page' ] );

			if ( hivepress()->get_version( 'marketplace' ) ) {
				add_filter( 'hivepress/v1/templates/order_footer_block', [ $this, 'alter_order_footer_block' ] );
			}

			if ( hivepress()->get_version( 'bookings' ) ) {
				add_filter( 'hivepress/v1/templates/booking_view_block', [ $this, 'alter_booking_view_block' ] );
				add_filter( 'hivepress/v1/templates/booking_view_page', [ $this, 'alter_booking_view_page' ] );
			}

			if ( hivepress()->get_version( 'requests' ) ) {
				add_filter( 'hivepress/v1/templates/offer_view_block/blocks', [ $this, 'alter_offer_view_blocks' ], 10, 2 );
			}
		}

		parent::__construct( $args );
	}

	/**
	 * Gets message draft.
	 *
	 * @deprecated since version 1.4.1.
	 * @return object
	 */
	public function get_message_draft() {
		return hivepress()->model->get_draft( 'message' );
	}

	/**
	 * Sends message email.
	 *
	 * @param object $message Message object.
	 * @param array  $args Email arguments.
	 */
	public function send_message_email( $message, $args = [] ) {

		// Get users.
		$sender    = $message->get_sender();
		$recipient = $message->get_recipient();

		if ( ! $sender || ! $recipient ) {
			return;
		}

		// Set email arguments.
		$email_args = [
			'recipient' => $recipient->get_email(),

			'tokens'    => [
				'sender'       => $sender,
				'recipient'    => $recipient,
				'message'      => $message,
				'user_name'    => $recipient->get_display_name(),
				'message_text' => $message->display_text(),
			],
		];

		if ( $message->get_listing__id() ) {

			/* translators: %s: listing title. */
			$email_args['subject'] = sprintf( hp\sanitize_html( __( 'New reply to "%s"', 'hivepress-messages' ) ), '%listing_title%' );

			$email_args['tokens']['listing_title'] = $message->get_listing__title();
		} else {

			/* translators: %s: sender name. */
			$email_args['subject'] = sprintf( hp\sanitize_html( __( 'New message from %s', 'hivepress-messages' ) ), '%sender_name%' );

			$email_args['tokens']['sender_name'] = $sender->get_display_name();
		}

		// Send email.
		( new Emails\Message_Send( hp\merge_arrays( $email_args, $args ) ) )->send();
	}

	/**
	 * Validates message.
	 *
	 * @param array  $errors Error messages.
	 * @param object $message Message object.
	 * @return array
	 */
	public function validate_message( $errors, $message ) {
		if ( ! $message->get_id() && empty( $errors ) ) {

			// Get keywords.
			$keywords = get_option( 'hp_message_blocked_keywords' );

			if ( $keywords ) {
				$keywords = array_filter( array_map( 'trim', explode( "\n", $keywords ) ) );

				// Check keywords.
				foreach ( $keywords as $keyword ) {
					if ( preg_match( '/' . preg_quote( $keyword, '/' ) . '/i', $message->get_text() ) ) {

						// Add error.
						$errors[] = esc_html__( 'Your message contains inappropriate content.', 'hivepress-messages' );

						break;
					}
				}
			}
		}

		return $errors;
	}

	/**
	 * Allows message attachment.
	 *
	 * @param mixed $value Option value.
	 * @return bool
	 */
	public function allow_message_attachment( $value ) {
		return $value && get_option( 'hp_message_enable_storage' );
	}

	/**
	 * Adds message fields.
	 *
	 * @param array $form Form arguments.
	 * @return array
	 */
	public function add_message_fields( $form ) {

		// Get file formats.
		$formats = hivepress()->request->get_context( 'message_attachment_types' );

		if ( ! is_array( $formats ) ) {
			$formats = array_filter( explode( '|', implode( '|', (array) get_option( 'hp_message_attachment_types' ) ) ) );

			hivepress()->request->set_context( 'message_attachment_types', $formats );
		}

		// Add attachment field.
		$form['fields']['attachment'] = [
			'label'     => hivepress()->translator->get_string( 'attachment' ),
			'type'      => 'attachment_upload',
			'formats'   => $formats,
			'protected' => true,
			'_model'    => 'attachment',
			'_external' => true,
			'_order'    => 20,
		];

		return $form;
	}

	/**
	 * Notifies recipient about unread messages.
	 *
	 * @param int $sender_id Sender ID.
	 * @param int $recipient_id Recipient ID.
	 */
	public function notify_recipient( $sender_id, $recipient_id ) {

		// Get first unread message.
		$message = Models\Message::query()->filter(
			[
				'sender'    => $sender_id,
				'recipient' => $recipient_id,
				'read'      => 0,
			]
		)->order( [ 'sent_date' => 'asc' ] )
		->get_first();

		if ( ! $message || $message->is_notified() ) {
			return;
		}

		// Get notification time.
		$time = (int) get_gmt_from_date( $message->get_sent_date(), 'U' ) + 15 * MINUTE_IN_SECONDS;

		if ( $time > time() ) {

			// Schedule another check.
			hivepress()->scheduler->add_action( 'hivepress/v1/models/message/notify', [ $sender_id, $recipient_id ], $time, null, false );

			return;
		}

		// Set notification flag.
		$message->set_notified( true )->save_notified();

		// Send email.
		$this->send_message_email(
			$message,
			[
				'tokens' => [
					'message_url' => hivepress()->router->get_url( 'messages_view_page', [ 'user_id' => $sender_id ] ) . '#message-' . $message->get_id(),
				],
			]
		);
	}

	/**
	 * Deletes old messages.
	 */
	public function delete_old_messages() {

		// @deprecated since version 1.2.1.
		if ( get_option( 'hp_message_expiration_period' ) ) {
			update_option( 'hp_message_storage_period', get_option( 'hp_message_expiration_period' ) );

			delete_option( 'hp_message_expiration_period' );
		}

		// Get storage period.
		$storage_period = absint( get_option( 'hp_message_storage_period' ) );

		// @deprecated since core version 1.3.4.
		if ( $storage_period ) {

			// Get message IDs.
			$message_ids = get_comments(
				[
					'type'       => 'hp_message',
					'fields'     => 'ids',
					'number'     => 50,

					'date_query' => [
						[
							'column' => 'comment_date_gmt',
							'before' => gmdate( 'Y-m-d H:i:s', time() - $storage_period * DAY_IN_SECONDS ),
						],
					],
				]
			);

			// Delete messages.
			foreach ( $message_ids as $message_id ) {
				wp_delete_comment( $message_id, true );
			}
		}

		// Delete message drafts.
		// @deprecated since version 1.4.1.
		if ( get_option( 'hp_message_allow_attachment' ) ) {
			Models\Message::query()->filter(
				[
					'recipient' => 0,
				]
			)->set_args(
				[
					'meta_query' => [
						[
							'key'     => 'hp_drafted',
							'compare' => 'NOT EXISTS',
						],
					],
				]
			)->limit( 100 )
			->delete();
		}

		// Delete message cache.
		if ( get_option( 'hp_message_allow_monitoring' ) ) {
			foreach ( get_users(
				[
					'role'   => 'administrator',
					'fields' => 'ids',
				]
			) as $user_id ) {
				hivepress()->cache->delete_user_cache( $user_id, null, 'models/message' );
			}
		}
	}

	/**
	 * Deletes user messages.
	 *
	 * @param int $user_id User ID.
	 */
	public function delete_user_messages( $user_id ) {
		Models\Message::query()->filter(
			[
				'sender' => $user_id,
			]
		)->delete();

		Models\Message::query()->filter(
			[
				'recipient' => $user_id,
			]
		)->delete();
	}

	/**
	 * Clears message cache.
	 *
	 * @param int    $message_id Message ID.
	 * @param object $message Message object.
	 */
	public function clear_message_cache( $message_id, $message ) {
		hivepress()->cache->delete_user_cache( $message->get_recipient__id(), null, 'models/message' );
	}

	/**
	 * Sets request context.
	 */
	public function set_request_context() {
		global $wpdb;

		// Check permissions.
		if ( ! get_option( 'hp_message_enable_storage' ) ) {
			return;
		}

		// Check authentication.
		if ( ! is_user_logged_in() ) {
			return;
		}

		// Get cached thread IDs.
		$thread_ids = hivepress()->cache->get_user_cache( get_current_user_id(), 'thread_ids', 'models/message' );

		if ( is_null( $thread_ids ) ) {

			// Get thread query.
			$thread_query = null;

			if ( get_option( 'hp_message_allow_monitoring' ) && current_user_can( 'manage_options' ) ) {
				$thread_query = $wpdb->prepare(
					"SELECT MAX(comment_ID) AS comment_ID FROM {$wpdb->comments}
					WHERE comment_type = %s AND comment_karma != 0
					GROUP BY user_id, comment_karma;",
					'hp_message'
				);
			} else {
				$thread_query = $wpdb->prepare(
					"SELECT MAX(comment_ID) AS comment_ID FROM {$wpdb->comments}
					WHERE comment_type = %s AND ( user_id = %d OR comment_karma = %d ) AND comment_karma != 0
					GROUP BY user_id, comment_karma;",
					'hp_message',
					get_current_user_id(),
					get_current_user_id()
				);
			}

			// Get thread IDs.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Results are cached below, there is no API for grouping comments; the query is prepared above.
			$thread_ids = array_column(
				$wpdb->get_results(
					$thread_query,
					ARRAY_A
				),
				'comment_ID'
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

			// Cache thread IDs.
			if ( count( $thread_ids ) <= 1000 ) {
				hivepress()->cache->set_user_cache( get_current_user_id(), 'thread_ids', 'models/message', $thread_ids );
			}
		}

		// Set request context.
		hivepress()->request->set_context( 'message_thread_ids', $thread_ids );

		// Check thread IDs.
		if ( ! $thread_ids ) {
			return;
		}

		// Get cached unread count.
		$unread_count = hivepress()->cache->get_user_cache( get_current_user_id(), 'unread_count', 'models/message' );

		if ( is_null( $unread_count ) ) {

			// Get unread count.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The count is cached below, there is no API for counting comments by comment_karma.
			$unread_count = absint(
				$wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*)
						FROM {$wpdb->comments}
						WHERE comment_type = %s AND comment_karma = %d
						AND comment_approved = %s",
						'hp_message',
						get_current_user_id(),
						'0'
					)
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			// Cache unread count.
			hivepress()->cache->set_user_cache( get_current_user_id(), 'unread_count', 'models/message', $unread_count );
		}

		// Set request context.
		if ( $unread_count ) {
			hivepress()->request->set_context( 'message_unread_count', $unread_count );
			hivepress()->request->set_context( 'notice_count', (int) hivepress()->request->get_context( 'notice_count' ) + $unread_count );
		}
	}

	/**
	 * Alters account menu.
	 *
	 * @param array $menu Menu arguments.
	 * @return array
	 */
	public function alter_account_menu( $menu ) {
		if ( hivepress()->request->get_context( 'message_thread_ids' ) ) {
			$menu_item = [
				'route'  => 'messages_thread_page',
				'_order' => 30,
			];

			if ( hivepress()->request->get_context( 'message_unread_count' ) ) {
				$menu_item['meta'] = hivepress()->request->get_context( 'message_unread_count' );
			}

			$menu['items']['messages_thread'] = $menu_item;
		}

		return $menu;
	}

	/**
	 * Alters messages view blocks.
	 *
	 * @param array  $blocks Block arguments.
	 * @param object $template Template object.
	 * @return array
	 */
	public function alter_messages_view_blocks( $blocks, $template ) {

		// Get recipient.
		$recipient = $template->get_context( 'recipient' );

		if ( $recipient && get_current_user_id() !== $recipient->get_id() ) {
			hivepress()->template->fetch_block( $blocks, 'message_send_form' );
		}

		return $blocks;
	}

	/**
	 * Alters message view blocks.
	 *
	 * @param array  $blocks Block arguments.
	 * @param object $template Template object.
	 * @return array
	 */
	public function alter_message_view_blocks( $blocks, $template ) {

		// Get message and recipient.
		$message   = $template->get_context( 'message' );
		$recipient = $template->get_context( 'recipient' );

		if ( $message ) {

			// Get CSS classes.
			$classes = [];

			if ( $message->is_read() ) {
				$classes[] = 'hp-message--read';
			}

			if ( ! in_array( get_current_user_id(), [ $message->get_sender__id(), $message->get_recipient__id() ], true ) ) {
				$classes[] = 'hp-message--monitored';
			}

			if ( $recipient ) {
				if ( $message->get_sender__id() === $recipient->get_id() ) {
					$classes[] = 'hp-message--sent';
				}

				if ( current_user_can( 'manage_options' ) || ( get_option( 'hp_message_allow_deletion' ) && get_current_user_id() === $message->get_sender__id() ) ) {

					// Add delete link.
					$blocks = hivepress()->template->merge_blocks(
						$blocks,
						[
							'message_header' => [
								'blocks' => [
									'message_delete_modal' => [
										'type'        => 'modal',
										'model'       => 'message',
										'title'       => esc_html__( 'Delete Message', 'hivepress-messages' ),
										'_capability' => 'read',
										'_order'      => 5,

										'blocks'      => [
											'message_delete_form' => [
												'type'   => 'form',
												'form'   => 'message_delete',
												'_order' => 10,
											],
										],
									],

									'message_delete_link'  => [
										'type'   => 'part',
										'path'   => 'message/view/message-delete-link',
										'_order' => 5,
									],
								],
							],
						]
					);
				}
			}

			// Add HTML attributes.
			$blocks = hivepress()->template->merge_blocks(
				$blocks,
				[
					'message_container' => [
						'attributes' => [
							'id'    => 'message-' . $message->get_id(),
							'class' => $classes,
						],
					],
				]
			);
		}

		return $blocks;
	}

	/**
	 * Alters listing view block.
	 *
	 * @param array $template Template arguments.
	 * @return array
	 */
	public function alter_listing_view_block( $template ) {
		return hivepress()->template->merge_blocks(
			$template,
			[
				'listing_actions_primary' => [
					'blocks' => [
						'message_send_modal' => [
							'type'        => 'modal',
							'model'       => 'listing',
							'title'       => hivepress()->translator->get_string( 'reply_to_listing' ),
							'_capability' => 'read',
							'_order'      => 5,

							'blocks'      => [
								'message_send_form' => [
									'type'   => 'message_send_form',
									'_order' => 10,
								],
							],
						],

						'message_send_link'  => [
							'type'   => 'part',
							'path'   => 'listing/view/block/message-send-link',
							'_order' => 10,
						],
					],
				],
			]
		);
	}

	/**
	 * Alters listing view page.
	 *
	 * @param array $template Template arguments.
	 * @return array
	 */
	public function alter_listing_view_page( $template ) {
		return hivepress()->template->merge_blocks(
			$template,
			[
				'listing_actions_primary' => [
					'blocks' => [
						'message_send_modal' => [
							'type'        => 'modal',
							'model'       => 'listing',
							'title'       => hivepress()->translator->get_string( 'reply_to_listing' ),
							'_capability' => 'read',
							'_order'      => 5,

							'blocks'      => [
								'message_send_form' => [
									'type'   => 'message_send_form',
									'_order' => 10,
								],
							],
						],

						'message_send_link'  => [
							'type'   => 'part',
							'path'   => 'listing/view/page/message-send-link',
							'_order' => 10,
						],
					],
				],
			]
		);
	}

	/**
	 * Alters vendor view block.
	 *
	 * @param array $template Template arguments.
	 * @return array
	 */
	public function alter_vendor_view_block( $template ) {
		return hivepress()->template->merge_blocks(
			$template,
			[
				'vendor_actions_primary' => [
					'blocks' => [
						'message_send_modal' => [
							'type'        => 'modal',
							'model'       => 'vendor',
							'title'       => hivepress()->translator->get_string( 'send_message' ),
							'_capability' => 'read',
							'_order'      => 5,

							'blocks'      => [
								'message_send_form' => [
									'type'   => 'message_send_form',
									'_order' => 10,
								],
							],
						],

						'message_send_link'  => [
							'type'   => 'part',
							'path'   => 'vendor/view/block/message-send-link',
							'_order' => 10,
						],
					],
				],
			]
		);
	}

	/**
	 * Alters vendor view page.
	 *
	 * @param array $template Template arguments.
	 * @return array
	 */
	public function alter_vendor_view_page( $template ) {
		return hivepress()->template->merge_blocks(
			$template,
			[
				'vendor_actions_primary' => [
					'blocks' => [
						'message_send_modal' => [
							'type'        => 'modal',
							'model'       => 'vendor',
							'title'       => hivepress()->translator->get_string( 'send_message' ),
							'_capability' => 'read',
							'_order'      => 5,

							'blocks'      => [
								'message_send_form' => [
									'type'   => 'message_send_form',
									'_order' => 10,
								],
							],
						],

						'message_send_link'  => [
							'type'   => 'part',
							'path'   => 'vendor/view/page/message-send-link',
							'_order' => 10,
						],
					],
				],
			]
		);
	}

	/**
	 * Alters user view block.
	 *
	 * @param array $template Template arguments.
	 * @return array
	 */
	public function alter_user_view_block( $template ) {
		return hivepress()->template->merge_blocks(
			$template,
			[
				'user_actions_primary' => [
					'blocks' => [
						'message_send_modal' => [
							'type'        => 'modal',
							'model'       => 'user',
							'title'       => hivepress()->translator->get_string( 'send_message' ),
							'_capability' => 'read',
							'_order'      => 5,

							'blocks'      => [
								'message_send_form' => [
									'type'   => 'message_send_form',
									'_order' => 10,
								],
							],
						],

						'message_send_link'  => [
							'type'   => 'part',
							'path'   => 'user/view/block/message-send-link',
							'_order' => 10,
						],
					],
				],
			]
		);
	}

	/**
	 * Alters user view page.
	 *
	 * @param array $template Template arguments.
	 * @return array
	 */
	public function alter_user_view_page( $template ) {
		return hivepress()->template->merge_blocks(
			$template,
			[
				'user_actions_primary' => [
					'blocks' => [
						'message_send_modal' => [
							'type'        => 'modal',
							'model'       => 'user',
							'title'       => hivepress()->translator->get_string( 'send_message' ),
							'_capability' => 'read',
							'_order'      => 5,

							'blocks'      => [
								'message_send_form' => [
									'type'   => 'message_send_form',
									'_order' => 10,
								],
							],
						],

						'message_send_link'  => [
							'type'   => 'part',
							'path'   => 'user/view/page/message-send-link',
							'_order' => 10,
						],
					],
				],
			]
		);
	}

	/**
	 * Alters order footer block.
	 *
	 * @param array $template Template arguments.
	 * @return array
	 */
	public function alter_order_footer_block( $template ) {
		return hivepress()->template->merge_blocks(
			$template,
			[
				'order_actions_primary' => [
					'blocks' => [
						'message_send_modal' => [
							'type'        => 'modal',
							'title'       => hivepress()->translator->get_string( 'send_message' ),
							'_capability' => 'read',
							'_order'      => 5,

							'blocks'      => [
								'message_send_form' => [
									'type'   => 'message_send_form',
									'_order' => 10,
								],
							],
						],

						'message_send_link'  => [
							'type'   => 'part',
							'path'   => 'order/view/page/message-send-link',
							'_order' => 10,
						],
					],
				],
			]
		);
	}

	/**
	 * Alters booking view block.
	 *
	 * @param array $template Template arguments.
	 * @return array
	 */
	public function alter_booking_view_block( $template ) {
		return hivepress()->template->merge_blocks(
			$template,
			[
				'booking_actions_primary' => [
					'blocks' => [
						'message_send_modal' => [
							'type'        => 'modal',
							'model'       => 'booking',
							'title'       => hivepress()->translator->get_string( 'send_message' ),
							'_capability' => 'read',
							'_order'      => 5,

							'blocks'      => [
								'message_send_form' => [
									'type'   => 'message_send_form',
									'_order' => 10,
								],
							],
						],

						'message_send_link'  => [
							'type'   => 'part',
							'path'   => 'booking/view/block/message-send-link',
							'_order' => 10,
						],
					],
				],
			]
		);
	}

	/**
	 * Alters booking view page.
	 *
	 * @param array $template Template arguments.
	 * @return array
	 */
	public function alter_booking_view_page( $template ) {
		return hivepress()->template->merge_blocks(
			$template,
			[
				'booking_actions_primary' => [
					'blocks' => [
						'message_send_modal' => [
							'type'        => 'modal',
							'model'       => 'booking',
							'title'       => hivepress()->translator->get_string( 'send_message' ),
							'_capability' => 'read',
							'_order'      => 5,

							'blocks'      => [
								'message_send_form' => [
									'type'   => 'message_send_form',
									'_order' => 10,
								],
							],
						],

						'message_send_link'  => [
							'type'   => 'part',
							'path'   => 'booking/view/page/message-send-link',
							'_order' => 10,
						],
					],
				],
			]
		);
	}

	/**
	 * Alters offer view blocks.
	 *
	 * @param array  $blocks Template blocks.
	 * @param object $template Template object.
	 * @return array
	 */
	public function alter_offer_view_blocks( $blocks, $template ) {

		// Get request.
		$request = $template->get_context( 'request' );

		if ( ! $request || get_current_user_id() !== $request->get_user__id() ) {
			return $blocks;
		}

		return hivepress()->template->merge_blocks(
			$blocks,
			[
				'offer_actions_primary' => [
					'blocks' => [
						'message_send_modal' => [
							'type'        => 'modal',
							'model'       => 'offer',
							'title'       => hivepress()->translator->get_string( 'send_message' ),
							'_capability' => 'read',
							'_order'      => 1,

							'blocks'      => [
								'message_send_form' => [
									'type'   => 'message_send_form',
									'_order' => 10,
								],
							],
						],

						'message_send_link'  => [
							'type'   => 'part',
							'path'   => 'offer/view/block/message-send-link',
							'_order' => 5,
						],
					],
				],
			]
		);
	}
}
