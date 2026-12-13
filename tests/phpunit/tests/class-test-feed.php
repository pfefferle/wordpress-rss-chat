<?php
/**
 * Tests for the Feed class (source: namespace decoration of the RSS2 feed).
 *
 * @package RSS_Chat
 * @group rss-chat
 * @group feed
 */

namespace RSS_Chat\Tests;

use RSS_Chat\Plugin;

/**
 * Feed tests.
 */
class Test_Feed extends TestCase {

	/**
	 * Set up: swallow the publish push.
	 */
	public function set_up(): void {
		parent::set_up();

		\add_filter( 'pre_http_request', array( $this, 'stub_http' ), 10, 3 );
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		\remove_filter( 'pre_http_request', array( $this, 'stub_http' ), 10 );
		parent::tear_down();
	}

	/**
	 * Stub any rss.chat write.
	 *
	 * @param mixed  $response Short-circuit value.
	 * @param array  $args     Request args.
	 * @param string $url      Request URL.
	 * @return array|mixed
	 */
	public function stub_http( $response, $args, $url ) {
		if ( false !== \strpos( $url, '/newpost' ) ) {
			return $this->mock_http_response( '{"id":1,"guid":"https://rss.chat/?id=1"}' );
		}
		return $response;
	}

	/**
	 * Render the site's RSS2 feed to a string.
	 *
	 * @return string
	 */
	private function render_feed() {
		$this->go_to( '/?feed=rss2' );

		/*
		 * The feed template calls header(); output has already started under
		 * PHPUnit, so swallow only that "headers already sent" warning.
		 */
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Test-only: scope a single expected warning.
		\set_error_handler(
			static function ( $errno, $errstr ) {
				return false !== \strpos( $errstr, 'Cannot modify header information' );
			}
		);

		ob_start();
		require ABSPATH . 'wp-includes/feed-rss2.php';
		$feed = (string) ob_get_clean();

		\restore_error_handler();

		return $feed;
	}

	/**
	 * The namespace and channel identity are declared when connected.
	 */
	public function test_declares_namespace_and_account() {
		$this->create_chat_post();

		$feed = $this->render_feed();

		$this->assertStringContainsString( 'xmlns:source="https://source.scripting.com/"', $feed );
		$this->assertStringContainsString( '<source:account service="rss.chat">me</source:account>', $feed );
		$this->assertStringContainsString( '<source:self>', $feed );
	}

	/**
	 * The namespace is added to the RSS2 feeds only.
	 */
	public function test_add_namespace() {
		$feed = new \RSS_Chat\Feed();

		foreach ( array( 'rss2', 'rss2-comments' ) as $type ) {
			$this->assertSame(
				array( 'source' => 'https://source.scripting.com/' ),
				$feed->add_namespace( array(), $type ),
				$type
			);
		}

		foreach ( array( 'rdf', 'atom', 'atom-comments' ) as $type ) {
			$this->assertSame( array(), $feed->add_namespace( array(), $type ), $type );
		}
	}

	/**
	 * A chat-format item carries markdown and a comments feed pointer.
	 */
	public function test_chat_item_has_source_elements() {
		$this->create_chat_post();

		$feed = $this->render_feed();

		$this->assertStringContainsString( '<source:markdown>', $feed );
		$this->assertStringContainsString( 'This is a chat post.', $feed );
		$this->assertStringContainsString( '<source:comments count=', $feed );
	}

	/**
	 * A standard post gets no item-level source: elements.
	 */
	public function test_non_chat_item_is_not_decorated() {
		self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_content' => 'Just a normal post.',
			)
		);

		$feed = $this->render_feed();

		$this->assertStringNotContainsString( '<source:markdown>', $feed );
	}

	/**
	 * Without a credential, the channel identity is omitted.
	 */
	public function test_channel_identity_omitted_when_disconnected() {
		Plugin::clear_account();
		$this->create_chat_post();

		$feed = $this->render_feed();

		$this->assertStringNotContainsString( '<source:account', $feed );
	}

	/**
	 * The comments count the feed advertises is the number of replies, not
	 * every comment row: likes are stored as comments too, and counting them
	 * would tell the network about replies its reply feed does not have.
	 */
	public function test_comments_count_ignores_likes() {
		$post_id = $this->create_chat_post();

		self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_content'  => 'a reply',
				'comment_approved' => 1,
			)
		);
		foreach ( array( 'carol', 'dave' ) as $screenname ) {
			self::factory()->comment->create(
				array(
					'comment_post_ID'  => $post_id,
					'comment_type'     => 'like',
					'comment_author'   => $screenname,
					'comment_approved' => 1,
				)
			);
		}

		$feed = $this->render_feed();

		$this->assertStringContainsString( '<source:comments count="1"', $feed );
	}

	/**
	 * A post with no comments at all needs no counting query: the feed is a
	 * public endpoint, polled often, with one item per synced post.
	 */
	public function test_reply_count_does_not_query_a_post_without_comments() {
		$this->create_chat_post();

		$before = \get_num_queries();
		$feed   = $this->render_feed();
		$after  = \get_num_queries();

		$this->assertStringContainsString( '<source:comments count="0"', $feed );

		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		\set_post_format( $post_id, 'chat' );

		$this->assertSame(
			$after - $before,
			$this->queries_rendering_feed(),
			'the second chat post costs no counting query either'
		);
	}

	/**
	 * Queries spent rendering the feed once.
	 *
	 * @return int
	 */
	private function queries_rendering_feed() {
		$before = \get_num_queries();
		$this->render_feed();
		return \get_num_queries() - $before;
	}
}
