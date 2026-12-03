<?php
/**
 * REST controller for the callbacks a scanner delivers.
 *
 * @package WordPressdotorg\Release_Scan
 */

declare( strict_types = 1 );

namespace WordPressdotorg\Release_Scan;

/**
 * Receives the scan callbacks of one directory: authenticates them, validates
 * their body, and hands them to the directory's scan class.
 *
 * A directory extends it, sets the properties below in its constructor, and
 * says how it finds a package: the plugin or theme a scan is about.
 *
 * @see \WP_REST_Controller
 */
abstract class Callback_Controller extends \WP_REST_Controller {

	/**
	 * Route base of the packages scans are about, such as `plugin`.
	 *
	 * @var string
	 */
	protected string $package_base = '';

	/**
	 * Name of the directory's scan class, a subclass of Scan.
	 *
	 * @var string
	 */
	protected string $scan = '';

	/**
	 * Return the post of the plugin or theme with the given slug.
	 *
	 * @param string $slug The plugin or theme slug.
	 * @return \WP_Post|null The post, or null when the directory has none by that slug.
	 */
	abstract protected function get_package( string $slug ): ?\WP_Post;

	/**
	 * Registers the route callbacks are delivered to.
	 *
	 * @see register_rest_route()
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->package_base . '/(?P<package>[^/]+)/' . $this->rest_base,
			array(
				'args'   => array(
					'package' => array(
						'description'       => __( 'The slug of the scanned plugin or theme.', 'wporg' ),
						'type'              => 'string',
						'validate_callback' => function ( mixed $value ): bool {
							return is_string( $value ) && '' !== $value && null !== $this->get_package( $value );
						},
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => $this->get_endpoint_args_for_item_schema( \WP_REST_Server::CREATABLE ),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	/**
	 * Checks that a callback carries the secret shared with the scanner as its bearer token.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return true|\WP_Error True when the token matches, WP_Error object otherwise.
	 */
	public function create_item_permissions_check( $request ): true|\WP_Error {
		$token    = trim( str_ireplace( 'bearer', '', (string) $request->get_header( 'authorization' ) ) );
		$constant = $this->scan::SECRET_CONSTANT;
		$secret   = defined( $constant ) ? (string) constant( $constant ) : '';

		if ( '' === $token || '' === $secret || ! hash_equals( $secret, $token ) ) {
			return new \WP_Error( 'not_authorized', __( 'Sorry! You cannot do that.', 'wporg' ), array( 'status' => \WP_Http::UNAUTHORIZED ) );
		}

		return true;
	}

	/**
	 * Receives a scan callback for the plugin or theme it was routed to.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error Response object on success, or WP_Error object on failure.
	 */
	public function create_item( $request ): \WP_REST_Response|\WP_Error {
		$scan = $this->scan;

		// JSON body params outrank URL params in get_param(); the URL segment is the routed identity.
		$post = $this->get_package( (string) $request->get_url_params()['package'] );
		if ( ! $post ) {
			return new \WP_Error( $scan::SUBJECT_TYPE . '_not_found', sprintf( '%s not found.', ucfirst( $scan::SUBJECT_TYPE ) ), array( 'status' => \WP_Http::NOT_FOUND ) );
		}

		$data = $request->get_json_params();
		if ( ! is_array( $data ) ) {
			$error = new \WP_Error( 'invalid_' . $scan::ERROR_SLUG . '_callback', sprintf( 'Invalid %s scan callback.', $scan::SCANNER_NAME ), array( 'status' => \WP_Http::BAD_REQUEST ) );
			$scan::record_invalid_callback( $post, $error );
			return $error;
		}

		// The payload must assert the same slug the callback was routed to.
		if ( ( $data['slug'] ?? '' ) !== $post->post_name ) {
			$error = new \WP_Error( 'invalid_' . $scan::ERROR_SLUG, sprintf( 'Security scan callback slug does not match the %s.', $scan::SUBJECT_TYPE ), array( 'status' => \WP_Http::BAD_REQUEST ) );
			$scan::record_invalid_callback( $post, $error, sanitize_text_field( (string) ( $data['scan_id'] ?? '' ) ) );
			return $error;
		}

		$result = $scan::handle_callback( $post, $data );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( array( 'success' => true ) );
	}

	/**
	 * Retrieves the schema of a callback body, per the integration contract.
	 *
	 * The schema is strict only about what a directory acts on: the REST
	 * server rejects violations before the callback runs, so anything
	 * stricter — length caps, unknown-field rejection, display-only enums —
	 * would void whole deliveries when the scanner evolves.
	 *
	 * @return array Item schema data.
	 */
	public function get_item_schema(): array {
		if ( $this->schema ) {
			return $this->schema;
		}

		$this->schema = array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'release-scan-callback',
			'type'       => 'object',
			'properties' => array(
				'status'          => array(
					'type'        => 'string',
					'enum'        => array( 'completed', 'failed' ),
					'required'    => true,
					'arg_options' => array(
						'validate_callback' => array( $this, 'validate_status' ),
					),
				),
				'scan_id'         => array(
					'type'      => 'string',
					'required'  => true,
					'minLength' => 1,
				),
				'subject_type'    => array(
					'type'     => 'string',
					'enum'     => array( $this->scan::SUBJECT_TYPE ),
					'required' => true,
				),
				'slug'            => array(
					'type'      => 'string',
					'required'  => true,
					'minLength' => 1,
				),
				'version'         => array(
					'type'      => 'string',
					'required'  => true,
					'minLength' => 1,
				),
				'release_ref'     => array(
					'type'      => 'string',
					'required'  => true,
					'minLength' => 1,
				),
				'completed_at'    => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'verdict_hash'    => array(
					'type'      => 'string',
					'minLength' => 1,
				),
				'findings_count'  => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'max_risk_score'  => array(
					'type' => 'number',
				),
				'findings'        => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						// Only the score is acted on; descriptive fields are read defensively.
						'required'   => array( 'risk_score' ),
						'properties' => array(
							'id'            => array(
								'type'      => 'string',
								'minLength' => 1,
							),
							'ref'           => array(
								'type'      => 'string',
								'minLength' => 1,
							),
							'title'         => array(
								'type'      => 'string',
								'minLength' => 1,
							),
							'severity'      => array(
								'type'      => 'string',
								'minLength' => 1,
							),
							'file_path'     => array(
								'type'      => 'string',
								'minLength' => 1,
							),
							'line'          => array(
								'type' => 'integer',
							),
							'code_snippet'  => array(
								'type' => 'string',
							),
							'explanation'   => array(
								'type' => 'string',
							),
							'risk_score'    => array(
								'type' => 'number',
							),
							'investigation' => array(
								'type'       => 'object',
								'properties' => array(
									'status'  => array(
										'type'      => 'string',
										'minLength' => 1,
									),
									'result'  => array(
										'type'      => 'string',
										'minLength' => 1,
									),
									'summary' => array(
										'type'      => 'string',
										'minLength' => 1,
									),
								),
							),
						),
					),
				),
				'severity_counts' => array(
					'type'                 => 'object',
					'additionalProperties' => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
				),
				'scanner_version' => array(
					'type' => 'string',
				),
				'report_url'      => array(
					'type'      => 'string',
					'format'    => 'uri',
					'minLength' => 1,
				),
				'error'           => array(
					'type'       => 'object',
					'properties' => array(
						'kind'    => array(
							'type'      => 'string',
							'required'  => true,
							'minLength' => 1,
						),
						'message' => array(
							'type'      => 'string',
							'required'  => true,
							'minLength' => 1,
						),
					),
				),
			),
		);

		return $this->schema;
	}

	/**
	 * Retrieves the route args, derived from the item schema.
	 *
	 * Core's schema-derived args validate only a request's effective value and
	 * skip a null. rest_parse_request_arg() validates every copy of a field the
	 * request carries, nulls included, before it sanitizes it.
	 *
	 * @param string $method Optional. HTTP method of the request.
	 * @return array Endpoint arguments.
	 */
	public function get_endpoint_args_for_item_schema( $method = \WP_REST_Server::CREATABLE ): array {
		$args = parent::get_endpoint_args_for_item_schema( $method );

		foreach ( array_keys( $args ) as $name ) {
			$args[ $name ]['sanitize_callback'] = 'rest_parse_request_arg';
		}

		return $args;
	}

	/**
	 * Validate that a callback body carries the fields its status implies.
	 *
	 * The contract has two halves — a completed scan reports a verdict, a
	 * failed one reports an error — and `required` cannot express either,
	 * being unconditional. Enforcing it here keeps the whole body schema in
	 * the controller, so create_item() runs only on a payload it can read directly.
	 *
	 * @param mixed            $value   The status value.
	 * @param \WP_REST_Request $request The request.
	 * @param string           $param   The parameter name.
	 * @return true|\WP_Error True when the body matches its status.
	 */
	public function validate_status( mixed $value, \WP_REST_Request $request, string $param ): true|\WP_Error {
		$valid = rest_validate_request_arg( $value, $request, $param );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$required = 'completed' === $value
			? array( 'verdict_hash', 'findings_count', 'severity_counts', 'max_risk_score', 'findings', 'report_url' )
			: array( 'error' );

		foreach ( $required as $field ) {
			if ( null === $request->get_param( $field ) ) {
				return new \WP_Error(
					'rest_missing_callback_param',
					/* translators: 1: Field name, 2: Callback status. */
					sprintf( __( '%1$s is required for a %2$s security scan callback.', 'wporg' ), $field, $value ),
					array( 'status' => \WP_Http::BAD_REQUEST )
				);
			}
		}

		return true;
	}
}
