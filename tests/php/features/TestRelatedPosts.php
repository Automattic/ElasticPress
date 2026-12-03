<?php
/**
 * Test related posts feature
 *
 * @package elasticpress
 */

namespace ElasticPressTest;

use ElasticPress;

/**
 * Related post test class
 */
class TestRelatedPosts extends BaseTestCase {

	/**
	 * Setup each test.
	 *
	 * @since 2.1
	 * @group related_posts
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
	}

	/**
	 * Clean up after each test. Reset our mocks
	 *
	 * @since 2.1
	 */
	public function tear_down() {
		$GLOBALS['wp_rest_server'] = null;

		parent::tear_down();

		$this->fired_actions = array();
	}

	/**
	 * Log action usage for tests
	 *
	 * @since  2.1
	 */
	public function action_ep_related_html_attached() {
		$this->fired_actions['ep_related_html_attached'] = true;
	}

	/**
	 * Test for related post args filter
	 *
	 * @group related_posts
	 */
	public function testFindRelatedPostFilter() {
		$post_id = $this->ep_factory->post->create( array( 'post_content' => 'findme test 1' ) );
		$this->ep_factory->post->create( array( 'post_content' => 'findme test 2' ) );
		$this->ep_factory->post->create(
			array(
				'post_content' => 'findme test 3',
				'post_type'    => 'page',
			)
		);

		ElasticPress\Elasticsearch::factory()->refresh_indices();

		ElasticPress\Features::factory()->activate_feature( 'related_posts' );

		ElasticPress\Features::factory()->setup_features();

		$related = ElasticPress\Features::factory()->get_registered_feature( 'related_posts' )->find_related( $post_id );
		$this->assertEquals( 1, count( $related ) );
		$this->assertTrue( isset( $related[0] ) && isset( $related[0]->elasticsearch ) );

		add_filter( 'ep_find_related_args', array( $this, 'find_related_posts_filter' ), 10, 1 );
		$related = ElasticPress\Features::factory()->get_registered_feature( 'related_posts' )->find_related( $post_id );
		$this->assertEquals( 2, count( $related ) );
		$this->assertTrue( isset( $related[0] ) && isset( $related[0]->elasticsearch ) );

		// Make sure it will use the number of posts to be returned.
		$related = ElasticPress\Features::factory()->get_registered_feature( 'related_posts' )->find_related( $post_id, 1 );
		$this->assertEquals( 1, count( $related ) );
		$this->assertTrue( isset( $related[0] ) && isset( $related[0]->elasticsearch ) );
	}

	/**
	 * Test for related posts query
	 *
	 * @group related_posts
	 */
	public function testGetRelatedQuery() {
		$post_id = $this->ep_factory->post->create( array( 'post_content' => 'findme test 1' ) );

		$related_post_title = 'related post test';
		$this->ep_factory->post->create(
			array(
				'post_title'   => $related_post_title,
				'post_content' => 'findme test 2',
			)
		);

		ElasticPress\Elasticsearch::factory()->refresh_indices();
		ElasticPress\Features::factory()->activate_feature( 'related_posts' );
		ElasticPress\Features::factory()->setup_features();

		$query = ElasticPress\Features::factory()->get_registered_feature( 'related_posts' )->get_related_query( $post_id, 1 );

		$this->assertTrue( $query->elasticsearch_success );
		$this->assertNotEmpty( $query->posts );
		$this->assertEquals( '1', $query->post_count );
		$this->assertEquals( $related_post_title, $query->posts[0]->post_title );
	}

	/**
	 * Activate the feature and start a new REST server, so the endpoint is registered.
	 */
	protected function setup_related_posts_endpoint() {
		ElasticPress\Features::factory()->activate_feature( 'related_posts' );
		ElasticPress\Features::factory()->setup_features();

		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();
	}

	/**
	 * Test that anonymous visitors get related posts for a published post.
	 *
	 * @group related_posts
	 */
	public function test_endpoint_returns_related_posts_for_published_posts() {
		$post_id    = $this->ep_factory->post->create( [ 'post_content' => 'findme related one' ] );
		$related_id = $this->ep_factory->post->create( [ 'post_content' => 'findme related two' ] );

		ElasticPress\Elasticsearch::factory()->refresh_indices();
		$this->setup_related_posts_endpoint();

		wp_set_current_user( 0 );

		$response = rest_do_request( new \WP_REST_Request( 'GET', "/wp/v2/posts/{$post_id}/related" ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ $related_id ], wp_list_pluck( $response->get_data(), 'id' ) );
	}

	/**
	 * Test that posts the visitor cannot see get the same 404 as posts that do not exist.
	 *
	 * @group related_posts
	 */
	public function test_endpoint_returns_404_for_posts_the_user_cannot_see() {
		$this->ep_factory->post->create( [ 'post_content' => 'findme related public' ] );

		$non_public_ids = [
			'draft'   => $this->ep_factory->post->create(
				[
					'post_content' => 'findme related draft',
					'post_status'  => 'draft',
				]
			),
			'private' => $this->ep_factory->post->create(
				[
					'post_content' => 'findme related private',
					'post_status'  => 'private',
				]
			),
			'missing' => PHP_INT_MAX,
		];

		ElasticPress\Elasticsearch::factory()->refresh_indices();
		$this->setup_related_posts_endpoint();

		$subscriber_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );

		foreach ( [ 0, $subscriber_id ] as $user_id ) {
			wp_set_current_user( $user_id );

			foreach ( $non_public_ids as $type => $post_id ) {
				$response = rest_do_request( new \WP_REST_Request( 'GET', "/wp/v2/posts/{$post_id}/related" ) );

				$this->assertSame( 404, $response->get_status(), "{$type} post, user {$user_id}" );
				$this->assertSame( 'rest_post_invalid_id', $response->get_data()['code'], "{$type} post, user {$user_id}" );
			}
		}
	}

	/**
	 * Test that users who can read a non-public post still get its related posts (block preview in the editor).
	 *
	 * @group related_posts
	 */
	public function test_endpoint_allows_users_who_can_read_the_post() {
		$author_id = $this->factory->user->create( [ 'role' => 'author' ] );

		$draft_id = $this->ep_factory->post->create(
			[
				'post_author'  => $author_id,
				'post_content' => 'findme related draft',
				'post_status'  => 'draft',
			]
		);

		$this->setup_related_posts_endpoint();

		wp_set_current_user( $author_id );

		$response = rest_do_request( new \WP_REST_Request( 'GET', "/wp/v2/posts/{$draft_id}/related" ) );

		$this->assertSame( 200, $response->get_status() );

		$other_author_id = $this->factory->user->create( [ 'role' => 'author' ] );
		wp_set_current_user( $other_author_id );

		$response = rest_do_request( new \WP_REST_Request( 'GET', "/wp/v2/posts/{$draft_id}/related" ) );

		$this->assertSame( 404, $response->get_status() );
	}

	/**
	 * Test the limits of the `number` parameter.
	 *
	 * @group related_posts
	 */
	public function test_endpoint_limits_number() {
		$post_id = $this->ep_factory->post->create( [ 'post_content' => 'findme related one' ] );

		ElasticPress\Elasticsearch::factory()->refresh_indices();
		$this->setup_related_posts_endpoint();

		wp_set_current_user( 0 );

		$expected_statuses = [
			-1  => 400,
			0   => 400,
			1   => 200,
			100 => 200,
			101 => 400,
		];

		foreach ( $expected_statuses as $number => $status ) {
			$request = new \WP_REST_Request( 'GET', "/wp/v2/posts/{$post_id}/related" );
			$request->set_param( 'number', $number );

			$this->assertSame( $status, rest_do_request( $request )->get_status(), "number={$number}" );
		}
	}

	/**
	 * Detect EP fire
	 *
	 * @param array $args Query args
	 * @return mixed
	 */
	public function find_related_posts_filter( $args ) {
		$args['post_type'] = array( 'post', 'page' );

		return $args;
	}
}
