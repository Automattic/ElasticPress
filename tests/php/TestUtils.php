<?php
/**
 * Test utils functionality
 *
 * @package elasticpress
 */

namespace ElasticPressTest;

use ElasticPress;
use ElasticPress\Utils;

/**
 * Dashboard test class
 */
class TestUtils extends BaseTestCase {

	/**
	 * Setup each test.
	 *
	 * @since 3.2
	 */
	public function set_up() {
		global $wpdb;
		parent::set_up();
		$wpdb->suppress_errors();

		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $admin_id );

		wp_set_current_user( $admin_id );

		ElasticPress\Elasticsearch::factory()->delete_all_indices();
		ElasticPress\Indexables::factory()->get( 'post' )->put_mapping();

		ElasticPress\Indexables::factory()->get( 'post' )->sync_manager->reset_sync_queue();

		$this->setup_test_post_type();

		$this->current_host = get_option( 'ep_host' );

		global $hook_suffix;
		$hook_suffix = 'sites.php';
		set_current_screen();
	}

	/**
	 * Clean up after each test.
	 *
	 * @since 3.2
	 */
	public function tear_down() {
		parent::tear_down();

		// Update since we are deleting to test notifications
		update_site_option( 'ep_host', $this->current_host );

		ElasticPress\Screen::factory()->set_current_screen( null );
	}

	/**
	 * Check that a site is indexable by default
	 *
	 * @since 3.2
	 * @group utils
	 */
	public function testIsSiteIndexableByDefault() {
		delete_option( 'ep_indexable' );

		$this->assertTrue( ElasticPress\Utils\is_site_indexable() );
	}

	/**
	 * Check that a spam site is NOT indexable by default
	 *
	 * @since 3.2
	 * @group utils
	 */
	public function testIsSiteIndexableByDefaultSpam() {
		delete_option( 'ep_indexable' );

		if ( is_multisite() ) {
			update_blog_status( get_current_blog_id(), 'spam', 1 );

			$this->assertFalse( ElasticPress\Utils\is_site_indexable() );

			update_blog_status( get_current_blog_id(), 'spam', 0 );
		} else {
			$this->assertTrue( ElasticPress\Utils\is_site_indexable() );
		}
	}

	/**
	 * Check that a site is not indexable after being set that way in the admin
	 *
	 * @since 3.2
	 * @group utils
	 */
	public function testIsSiteIndexableDisabled() {
		update_option( 'ep_indexable', 'no' );

		if ( is_multisite() ) {
			$this->assertFalse( ElasticPress\Utils\is_site_indexable() );
		} else {
			$this->assertTrue( ElasticPress\Utils\is_site_indexable() );
		}
	}

	/**
	 * Tests the sanitize_credentials utils function.
	 *
	 * @return void
	 */
	public function testSanitizeCredentials() {

		// First test anything that is not an array.
		$creds = \ElasticPress\Utils\sanitize_credentials( false );
		$this->assertTrue( is_array( $creds ) );

		$this->assertArrayHasKey( 'username', $creds );
		$this->assertArrayHasKey( 'token', $creds );

		$this->assertSame( '', $creds['username'] );
		$this->assertSame( '', $creds['token'] );

		// Then test arrays with invalid data.
		$creds = \ElasticPress\Utils\sanitize_credentials( [] );

		$this->assertTrue( is_array( $creds ) );

		$this->assertArrayHasKey( 'username', $creds );
		$this->assertArrayHasKey( 'token', $creds );

		$this->assertSame( '', $creds['username'] );
		$this->assertSame( '', $creds['token'] );

		$creds = \ElasticPress\Utils\sanitize_credentials(
			[
				'username' => '<strong>hello</strong> world',
				'token'    => 'able <script>alert("baker");</script>',
			]
		);

		$this->assertTrue( is_array( $creds ) );

		$this->assertArrayHasKey( 'username', $creds );
		$this->assertArrayHasKey( 'token', $creds );

		$this->assertSame( 'hello world', $creds['username'] );
		$this->assertSame( 'able', $creds['token'] );

		// Finally, test with valid data.
		$creds = \ElasticPress\Utils\sanitize_credentials(
			[
				'username' => 'my-user-name',
				'token'    => 'my-token',
			]
		);

		$this->assertTrue( is_array( $creds ) );

		$this->assertArrayHasKey( 'username', $creds );
		$this->assertArrayHasKey( 'token', $creds );

		$this->assertSame( 'my-user-name', $creds['username'] );
		$this->assertSame( 'my-token', $creds['token'] );
	}

	/**
	 * Tests the is_indexing function.
	 *
	 * @return void
	 */
	public function testIsIndexing() {

		// VIP: We use per-site option
		update_option( 'ep_index_meta', [ 'method' => 'test' ] );

		$this->assertTrue( ElasticPress\Utils\is_indexing() );

		// VIP: We use per-site option
		delete_option( 'ep_index_meta' );

		$this->assertFalse( ElasticPress\Utils\is_indexing() );
	}

	/**
	 * Tests get_term_object_ids() returns each object once, in ascending order, across several terms
	 *
	 * @since 5.4.0
	 * @group utils
	 */
	public function test_get_term_object_ids_for_several_terms() {
		$term_1 = $this->factory->term->create( [ 'taxonomy' => 'post_tag' ] );
		$term_2 = $this->factory->term->create( [ 'taxonomy' => 'post_tag' ] );

		$in_both   = $this->factory->post->create();
		$in_term_2 = $this->factory->post->create();
		$in_term_1 = $this->factory->post->create();
		wp_set_object_terms( $in_both, [ $term_1, $term_2 ], 'post_tag' );
		wp_set_object_terms( $in_term_2, [ $term_2 ], 'post_tag' );
		wp_set_object_terms( $in_term_1, [ $term_1 ], 'post_tag' );

		$expected = [ $in_both, $in_term_2, $in_term_1 ];

		// Both terms in one query
		$this->assertSame( $expected, Utils\get_term_object_ids( [ $term_1, $term_2 ], 'post_tag' ) );

		// One object ID per query, so each term is queried separately and their results are merged
		add_filter(
			'ep_term_object_ids_chunk_size',
			function () {
				return 1;
			}
		);

		$this->assertSame( $expected, Utils\get_term_object_ids( [ $term_1, $term_2 ], 'post_tag' ) );
		$this->assertSame( [], Utils\get_term_object_ids( [ $term_1 ], 'category' ) );
		$this->assertSame( [], Utils\get_term_object_ids( [], 'post_tag' ) );
	}

	/**
	 * Tests get_term_object_ids() stops at the limit, counting objects shared by several terms once
	 *
	 * @since 5.4.0
	 * @group utils
	 */
	public function test_get_term_object_ids_limit() {
		$term_1 = $this->factory->term->create( [ 'taxonomy' => 'post_tag' ] );
		$term_2 = $this->factory->term->create( [ 'taxonomy' => 'post_tag' ] );

		$post_ids = $this->factory->post->create_many( 4 );
		wp_set_object_terms( $post_ids[0], [ $term_1, $term_2 ], 'post_tag' );
		wp_set_object_terms( $post_ids[1], [ $term_1, $term_2 ], 'post_tag' );
		wp_set_object_terms( $post_ids[2], [ $term_2 ], 'post_tag' );
		wp_set_object_terms( $post_ids[3], [ $term_2 ], 'post_tag' );

		// One object ID per query, so each term is its own batch and the second one repeats the first one's objects
		add_filter(
			'ep_term_object_ids_chunk_size',
			function () {
				return 1;
			}
		);

		$this->assertSame( array_slice( $post_ids, 0, 3 ), Utils\get_term_object_ids( [ $term_1, $term_2 ], 'post_tag', 3 ) );
		$this->assertSame( $post_ids, Utils\get_term_object_ids( [ $term_1, $term_2 ], 'post_tag' ) );
	}

	/**
	 * Test the `get_request_id_base` function
	 *
	 * @since 4.5.0
	 */
	public function testGetRequestIdBase() {
		/**
		 * Use the `ep_index_prefix` filter so `get_index_prefix()` can return something.
		 */
		$custom_index_prefix = function() {
			return 'custom-prefix';
		};
		add_filter( 'ep_index_prefix', $custom_index_prefix );
		$this->assertEquals( 'customprefix', Utils\get_request_id_base() ); // `-` are removed

		/**
		 * Test the `ep_request_id_base` filter
		 */
		$custom_request_id_base = function( $base ) {
			return $base . '-plus';
		};
		add_filter( 'ep_request_id_base', $custom_request_id_base );
		$this->assertEquals( 'customprefix-plus', Utils\get_request_id_base() );
	}

	/**
	 * Test the `generate_request_id` function
	 *
	 * @since 4.5.0
	 */
	public function testGenerateRequestId() {
		$this->assertMatchesRegularExpression( '/[0-9a-f]{32}/', Utils\generate_request_id() );

		/**
		 * Use the `ep_request_id_base` filter so `get_request_id_base()` can return something.
		 */
		$custom_request_id_base = function() {
			return 'indexprefix';
		};
		add_filter( 'ep_request_id_base', $custom_request_id_base );
		$this->assertMatchesRegularExpression( '/indexprefix[0-9a-f]{32}/', Utils\generate_request_id() );

		/**
		 * Test the `ep_request_id` filter
		 */
		$custom_request_id = function( $request_id ) {
			$this->assertMatchesRegularExpression( '/indexprefix[0-9a-f]{32}/', $request_id );
			return 'totally-new-request-id';
		};
		add_filter( 'ep_request_id', $custom_request_id );
		$this->assertEquals( 'totally-new-request-id', Utils\generate_request_id() );
	}

	/**
	 * Test the `get_capability` function
	 *
	 * @since 4.5.0
	 */
	public function testGetCapability() {
		$this->assertSame( 'manage_elasticpress', Utils\get_capability() );

		/**
		 * Test the `ep_capability` filter.
		 */
		$change_cap_name = function( $cap ) {
			$this->assertSame( 'manage_elasticpress', $cap );
			return 'custom_manage_ep';
		};
		add_filter( 'ep_capability', $change_cap_name );

		$this->assertSame( 'custom_manage_ep', Utils\get_capability() );
	}

	/**
	 * Test the `get_network_capability` function
	 *
	 * @since 4.5.0
	 */
	public function testGetNetworkCapability() {
		$this->assertSame( 'manage_network_elasticpress', Utils\get_network_capability() );

		/**
		 * Test the `ep_network_capability` filter.
		 */
		$change_cap_name = function( $cap ) {
			$this->assertSame( 'manage_network_elasticpress', $cap );
			return 'custom_manage_network_ep';
		};
		add_filter( 'ep_network_capability', $change_cap_name );

		$this->assertSame( 'custom_manage_network_ep', Utils\get_network_capability() );
	}

	/**
	 * Test the `get_post_map_capabilities` function
	 *
	 * @since 4.5.0
	 */
	public function testGetPostMapCapabilities() {
		$expected = [
			'edit_post'          => 'manage_elasticpress',
			'edit_posts'         => 'manage_elasticpress',
			'edit_others_posts'  => 'manage_elasticpress',
			'publish_posts'      => 'manage_elasticpress',
			'read_post'          => 'manage_elasticpress',
			'read_private_posts' => 'manage_elasticpress',
			'delete_post'        => 'manage_elasticpress',
		];

		$this->assertSame( $expected, Utils\get_post_map_capabilities() );
	}

	/**
	 * Test the `get_elasticsearch_error_reason` function
	 *
	 * @since 4.6.0
	 */
	public function testGetElasticsearchErrorReason() {
		// Strings should be returned without any change
		$this->assertSame( 'Some message', Utils\get_elasticsearch_error_reason( 'Some message' ) );

		// Objects will be returned after passing through var_export()
		$object = (object) [ 'attribute' => 'this will be an object' ];
		$return = Utils\get_elasticsearch_error_reason( $object );
		$this->assertIsString( $return );
		$this->assertStringContainsString( 'attribute', $return );
		$this->assertStringContainsString( 'this will be an object', $return );

		// `reason` in the array root
		$reason_root = [ 'reason' => 'Error reason' ];
		$this->assertSame( 'Error reason', Utils\get_elasticsearch_error_reason( $reason_root ) );

		// array with `error`
		$reason_in_single_error_array = [
			'result' => [
				'error' => [
					'root_cause' => [
						[
							'reason' => 'Error reason',
						],
					],
				],
			],
		];
		$this->assertSame( 'Error reason', Utils\get_elasticsearch_error_reason( $reason_in_single_error_array ) );

		// array with `errors`
		$reason_in_errors_array = [
			'result' => [
				'errors' => [
					'some error',
				],
				'items'  => [
					[
						'index' => [
							'error' => [
								'reason' => 'Error reason',
							],
						],
					],
				],
			],
		];
		$this->assertSame( 'Error reason', Utils\get_elasticsearch_error_reason( $reason_in_errors_array ) );

		// For something that is an array but does not have a format of an error, return an empty string
		$not_an_error = [
			'results' => [ 1, 2, 3 ],
		];
		$this->assertSame( '', Utils\get_elasticsearch_error_reason( $not_an_error ) );
	}
}
