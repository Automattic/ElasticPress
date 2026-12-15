<?php
/**
 * Test health check elasticsearch functionality.
 *
 * @since 4.4.1
 * @package elasticpress
 */

namespace ElasticPressTest;

use ElasticPress\Elasticsearch;
use WP_Site_Health;
use WP_Ajax_UnitTestCase;
use WPAjaxDieContinueException;

/**
 *  Health check elasticsearch test class
 */
class TestHealthCheckElasticsearch extends WP_Ajax_UnitTestCase {

	/**
	 * Test if the test is registered
	 */
	public function testIsRegistered() {
		$tests = WP_Site_Health::get_tests();

		$this->assertArrayHasKey( 'elasticpress-health-check-elasticsearch', $tests['async'] );
	}

	/**
	 * Test ajax output.
	 */
	public function testAjaxOutput() {
		$this->prepare_site_health_request(); // VIP: Site Health nonce (#289)

		// Make the request.
		try {
			$this->_handleAjax( 'health-check-elasticpress-health-check-elasticsearch' );
		} catch ( WPAjaxDieContinueException $e ) {
			unset( $e );
		}

		$response = json_decode( $this->_last_response, true );

		$this->assertTrue( $response['success'] );
		$this->assertEquals( 'Your site can connect to Elasticsearch.', $response['data']['label'] );
		$this->assertEquals( 'good', $response['data']['status'] );
		$this->assertEquals( 'ElasticPress', $response['data']['badge']['label'] );
		$this->assertEquals( 'green', $response['data']['badge']['color'] );
	}

	/**
	 * Test ajax output when host is not set.
	 */
	public function testAjaxOutPutWhenHostIsNotSet() {
		$this->prepare_site_health_request(); // VIP: Site Health nonce (#289)

		add_filter( 'ep_host', '__return_empty_string' );

		// Make the request.
		try {
			$this->_handleAjax( 'health-check-elasticpress-health-check-elasticsearch' );
		} catch ( WPAjaxDieContinueException $e ) {
			unset( $e );
		}

		$response = json_decode( $this->_last_response, true );

		$this->assertTrue( $response['success'] );
		$this->assertEquals( 'Your site could not connect to Elasticsearch', $response['data']['label'] );
		$this->assertEquals( 'critical', $response['data']['status'] );
		$this->assertEquals( 'ElasticPress', $response['data']['badge']['label'] );
		$this->assertEquals( 'red', $response['data']['badge']['color'] );
		$this->assertEquals( 'The Elasticsearch host is not set.', $response['data']['description'] );
	}

	/**
	 * Test ajax output when host is not valid.
	 */
	public function testAjaxOutPutWhenHostIsNotValid() {
		$this->prepare_site_health_request(); // VIP: Site Health nonce (#289)

		add_filter( 'ep_elasticsearch_version', '__return_false' );

		// Make the request.
		try {
			$this->_handleAjax( 'health-check-elasticpress-health-check-elasticsearch' );
		} catch ( WPAjaxDieContinueException $e ) {
			unset( $e );
		}

		$response = json_decode( $this->_last_response, true );

		$this->assertTrue( $response['success'] );
		$this->assertEquals( 'Your site could not connect to Elasticsearch', $response['data']['label'] );
		$this->assertEquals( 'critical', $response['data']['status'] );
		$this->assertEquals( 'ElasticPress', $response['data']['badge']['label'] );
		$this->assertEquals( 'red', $response['data']['badge']['color'] );
		$this->assertEquals( 'Check if your Elasticsearch host URL is correct and you have the right access to the host.', $response['data']['description'] );
	}

	/**
	 * Test ajax output when elasticpress.io host is not valid.
	 */
	public function testAjaxOutPutWhenEpioHostIsNotValid() {
		$this->prepare_site_health_request(); // VIP: Site Health nonce (#289)

		$ep_host = function () {
			return 'elasticpress.io/random-string';
		};
		add_filter( 'ep_host', $ep_host );
		add_filter( 'ep_elasticsearch_version', '__return_false' );

		// Make the request.
		try {
			$this->_handleAjax( 'health-check-elasticpress-health-check-elasticsearch' );
		} catch ( WPAjaxDieContinueException $e ) {
			unset( $e );
		}

		$response = json_decode( $this->_last_response, true );

		$this->assertTrue( $response['success'] );
		$this->assertEquals( 'Your site could not connect to Elasticsearch', $response['data']['label'] );
		$this->assertEquals( 'critical', $response['data']['status'] );
		$this->assertEquals( 'ElasticPress', $response['data']['badge']['label'] );
		$this->assertEquals( 'red', $response['data']['badge']['color'] );
		$this->assertEquals( 'Check if your credentials to ElasticPress.io host are correct.', $response['data']['description'] );

		remove_filter( 'ep_host', $ep_host );
		remove_filter( 'ep_elasticsearch_version', '__return_false' );

		// refetch the elasticsearch version. This is needed because this test has changed the value.
		Elasticsearch::factory()->get_elasticsearch_version( true );
	}

	/**
	 * Log in as a user who can see Site Health (a super admin on multisite) and set the nonce sent by the Site Health screen.
	 */
	protected function prepare_site_health_request() {
		// VIP: Needed by the health check backport (#289) of upstream 5.3.7
		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );

		if ( is_multisite() ) {
			grant_super_admin( $admin_id );
		}

		wp_set_current_user( $admin_id );

		$_POST['_wpnonce'] = wp_create_nonce( 'health-check-site-status' );
	}
}
