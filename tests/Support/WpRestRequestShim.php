<?php
/**
 * Minimal WP_REST_Request shim for tests.
 *
 * @package AntiSpam\Tests
 */

declare( strict_types = 1 );

if ( ! class_exists( 'WP_REST_Request' ) ) {
	/**
	 * Just enough of WP_REST_Request for controller tests.
	 */
	class WP_REST_Request {

		/**
		 * Request parameters.
		 *
		 * @var array<string,mixed>
		 */
		private array $params;

		/**
		 * HTTP method.
		 *
		 * @var string
		 */
		private string $method = 'GET';

		/**
		 * Route.
		 *
		 * @var string
		 */
		private string $route = '';

		/**
		 * Builds a request.
		 *
		 * Two shapes on purpose: WordPress itself takes `( method, route, attributes )`, while the
		 * unit suite has always built one from a parameter map. Accepting both keeps the shim an
		 * honest stand-in for the class the analyser sees (`PHPStan` reads this file).
		 *
		 * @param string|array<string,mixed> $method_or_params HTTP method, or the parameter map.
		 * @param string                     $route            Route, when a method was given.
		 * @param array<string,mixed>        $attributes      Request attributes.
		 */
		public function __construct( $method_or_params = '', string $route = '', array $attributes = array() ) {
			if ( \is_array( $method_or_params ) ) {
				$this->params = $method_or_params;

				return;
			}

			$this->method = $method_or_params;
			$this->route  = $route;
			$this->params = \is_array( $attributes['params'] ?? null ) ? $attributes['params'] : array();
		}

		/**
		 * HTTP method.
		 *
		 * @return string
		 */
		public function get_method(): string {
			return $this->method;
		}

		/**
		 * Route the request was built for.
		 *
		 * @return string
		 */
		public function get_route(): string {
			return $this->route;
		}

		/**
		 * Sets a parameter (integrations dispatch real requests; unit tests pass a map).
		 *
		 * @param string $key   Parameter name.
		 * @param mixed  $value Value.
		 * @return void
		 */
		public function set_param( string $key, $value ): void {
			$this->params[ $key ] = $value;
		}

		/**
		 * Sets the query string parameters.
		 *
		 * @param array<string,mixed> $params Parameters.
		 * @return void
		 */
		public function set_query_params( array $params ): void {
			$this->params = \array_merge( $this->params, $params );
		}

		/**
		 * Reads a parameter.
		 *
		 * @param string $key Parameter name.
		 * @return mixed
		 */
		public function get_param( string $key ) {
			return $this->params[ $key ] ?? null;
		}
	}
}
