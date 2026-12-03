<?php
/**
 * Test document feature
 *
 * @package elasticpress
 */

namespace ElasticPressTest;

use ElasticPress;
use WP_Comment_Query;

/**
 * Document test class
 */
class TestComments extends BaseTestCase {

	/**
	 * Setup each test.
	 *
	 * @since 3.6.0
	 */
	public function set_up() {
		global $wpdb;
		parent::set_up();
		$wpdb->suppress_errors();

		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );

		wp_set_current_user( $admin_id );

		ElasticPress\Elasticsearch::factory()->delete_all_indices();
		ElasticPress\Indexables::factory()->get( 'post' )->put_mapping();

		ElasticPress\Indexables::factory()->get( 'post' )->sync_manager->reset_sync_queue();

		$this->setup_test_post_type();

		set_current_screen( 'front' );
	}

	/**
	 * Clean up after each test. Reset our mocks
	 *
	 * @since 3.6.0
	 */
	public function tear_down() {
		parent::tear_down();

		global $hook_suffix;
		$hook_suffix = 'sites.php';

		set_current_screen();

		$this->fired_actions = array();
	}

	/**
	 * Get Comment feature
	 *
	 * @since  3.6.0
	 * @return ElasticPress\Feature\Comments
	 */
	protected function get_feature() {
		return ElasticPress\Features::factory()->get_registered_feature( 'comments' );
	}

	/**
	 * Test Comment Feature slug and title
	 *
	 * @since  3.6.0
	 * @group comments
	 */
	public function testConstruct() {
		$instance = new ElasticPress\Feature\Comments\Comments();

		$this->assertEquals( 'comments', $instance->slug );
		$this->assertEquals( 'Comments', $instance->title );
	}

	/**
	 * Test Comment Feature box summary
	 *
	 * @since  3.6.0
	 * @group comments
	 */
	public function testBoxSummary() {
		ob_start();
		$this->get_feature()->output_feature_box_summary();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'Improve comment search relevancy and query performance.', $output );
	}

	/**
	 * Test Comment Feature box long text
	 *
	 * @since  3.6.0
	 * @group comments
	 */
	public function testBoxLong() {
		ob_start();
		$this->get_feature()->output_feature_box_long();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'This feature will empower your website to overcome traditional WordPress comment search and query limitations that can present themselves at scale.', $output );
	}

	/**
	 * Test enable integration
	 *
	 * @since  3.6.0
	 * @group comments
	 */
	public function testIntegrateSearchQueries() {
		$this->assertTrue( $this->get_feature()->integrate_search_queries( true, null ) );
		$this->assertFalse( $this->get_feature()->integrate_search_queries( false, null ) );

		$query = new WP_Comment_Query(
			[
				'ep_integrate' => false,
			]
		);

		$this->assertFalse( $this->get_feature()->integrate_search_queries( true, $query ) );

		$query = new WP_Comment_Query(
			[
				'ep_integrate' => 0,
			]
		);

		$this->assertFalse( $this->get_feature()->integrate_search_queries( true, $query ) );

		$query = new WP_Comment_Query(
			[
				'ep_integrate' => 'false',
			]
		);

		$this->assertFalse( $this->get_feature()->integrate_search_queries( true, $query ) );

		$query = new WP_Comment_Query(
			[
				'search' => 'blog',
			]
		);

		$this->assertTrue( $this->get_feature()->integrate_search_queries( false, $query ) );
	}

	/**
	 * Test Comment Feature status
	 *
	 * @since  3.6.0
	 * @group comments
	 */
	public function testRequirementsStatus() {
		$status = $this->get_feature()->requirements_status();

		$this->assertEquals( 1, $status->code );
	}

	/**
	 * Test that the comments endpoint omits comments on password-protected posts for anonymous visitors.
	 *
	 * @group comments
	 */
	public function test_endpoint_omits_comments_on_password_protected_posts() {
		$fixtures = $this->create_findme_comments();

		$later_protected_post_id = $this->ep_factory->post->create();
		$stale_comment_id        = $this->ep_factory->comment->create(
			[
				'comment_content' => 'findme stale protected comment',
				'comment_post_ID' => $later_protected_post_id,
			]
		);

		wp_update_post(
			[
				'ID'            => $later_protected_post_id,
				'post_password' => 'secret',
			]
		);

		ElasticPress\Elasticsearch::factory()->refresh_indices();

		wp_set_current_user( 0 );

		$response = $this->request_comment_search();

		$this->assertArrayHasKey( $fixtures['public_comment_id'], $response );
		$this->assertEquals( 'findme public comment', $response[ $fixtures['public_comment_id'] ]['content'] );

		$this->assertArrayNotHasKey( $stale_comment_id, $response );
		$this->assertArrayNotHasKey( $fixtures['protected_comment_id'], $response );

		$encoded = wp_json_encode( $response );
		$this->assertStringNotContainsString( 'findme stale protected comment', $encoded );
		$this->assertStringNotContainsString( 'findme protected comment', $encoded );
	}

	/**
	 * Test that users who can edit the parent post still get its comments from the endpoint.
	 *
	 * @group comments
	 */
	public function test_endpoint_includes_password_protected_comments_for_editors() {
		$fixtures = $this->create_findme_comments();

		$editor_id = $this->factory->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor_id );

		$response = $this->request_comment_search();

		$this->assertArrayHasKey( $fixtures['public_comment_id'], $response );
		$this->assertArrayHasKey( $fixtures['protected_comment_id'], $response );
		$this->assertEquals( 'findme protected comment', $response[ $fixtures['protected_comment_id'] ]['content'] );
	}

	/**
	 * Test that a visitor with the correct post password cookie gets protected comments from the endpoint.
	 *
	 * @group comments
	 */
	public function test_endpoint_includes_password_protected_comments_with_password_cookie() {
		$fixtures = $this->create_findme_comments();

		wp_set_current_user( 0 );
		$this->set_post_password_cookie( 'secret' );

		$response = $this->request_comment_search();

		$this->assertArrayHasKey( $fixtures['public_comment_id'], $response );
		$this->assertArrayHasKey( $fixtures['protected_comment_id'], $response );
		$this->assertEquals( 'findme protected comment', $response[ $fixtures['protected_comment_id'] ]['content'] );
	}

	/**
	 * Activate the feature, then create a public comment and a password-protected comment sharing a search term.
	 *
	 * @return array {
	 *     @type int $public_comment_id    Comment on a public post.
	 *     @type int $protected_comment_id Comment on a password-protected post.
	 * }
	 */
	protected function create_findme_comments() {
		unset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] );

		ElasticPress\Features::factory()->activate_feature( 'comments' );
		ElasticPress\Features::factory()->setup_features();

		ElasticPress\Indexables::factory()->get( 'comment' )->put_mapping();
		ElasticPress\Indexables::factory()->get( 'comment' )->sync_manager->reset_sync_queue();

		$this->get_feature()->search_setup();

		$public_post_id    = $this->ep_factory->post->create();
		$public_comment_id = $this->ep_factory->comment->create(
			[
				'comment_content' => 'findme public comment',
				'comment_post_ID' => $public_post_id,
			]
		);

		$protected_post_id    = $this->ep_factory->post->create(
			[
				'post_password' => 'secret',
			]
		);
		$protected_comment_id = $this->ep_factory->comment->create(
			[
				'comment_content' => 'findme protected comment',
				'comment_post_ID' => $protected_post_id,
			]
		);

		ElasticPress\Elasticsearch::factory()->refresh_indices();

		return [
			'public_comment_id'    => $public_comment_id,
			'protected_comment_id' => $protected_comment_id,
		];
	}

	/**
	 * Request a comment search from the endpoint callback.
	 *
	 * @param string $search Search term.
	 * @return array
	 */
	protected function request_comment_search( $search = 'findme' ) {
		$request = new \WP_REST_Request( 'GET', '/elasticpress/v1/comments' );
		$request->set_param( 's', $search );

		return $this->get_feature()->handle_comments_search( $request );
	}

	/**
	 * Set the WordPress post password cookie.
	 *
	 * @param string $password Post password.
	 */
	protected function set_post_password_cookie( $password ) {
		require_once ABSPATH . WPINC . '/class-phpass.php';

		$hasher = new \PasswordHash( 8, true );

		$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = $hasher->HashPassword( $password );
	}
}
