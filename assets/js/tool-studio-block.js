/**
 * RightBlogger Tool Studio — Gutenberg block (editor script).
 *
 * No build step: this uses the wp.* globals WordPress already enqueues
 * (wp-blocks, wp-element, wp-block-editor, wp-components, wp-i18n,
 * wp-api-fetch), declared as dependencies when the script is registered in
 * rightblogger.php.
 *
 * The block lets an editor pick one of their RightBlogger Tool Studio tools
 * from a dropdown (populated from /rightblogger/v1/studio-tools, which proxies
 * to RightBlogger server-side using the stored connection key). It's a dynamic
 * block: only the chosen tool hash is saved, and the real embed snippet is
 * rendered on the front end by render_studio_tool_block() in PHP.
 */
( function ( wp ) {
	'use strict';

	if ( ! wp || ! wp.blocks || ! wp.element ) {
		return;
	}

	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var registerBlockType = wp.blocks.registerBlockType;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var apiFetch = wp.apiFetch;
	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;

	// White-label config injected from PHP via wp_localize_script. Falls back to
	// RightBlogger branding when not white-label / not provided, so the editor
	// block never leaks "RightBlogger" on an agency's client site.
	var CONFIG = ( typeof window !== 'undefined' && window.rightbloggerStudioBlock ) || {};
	var IS_WHITE_LABEL = !! CONFIG.isWhiteLabel;
	// Brand for inline references. Empty when white-label has no org name, so we
	// fall back to neutral wording instead of leaking "RightBlogger".
	var BRAND = CONFIG.brandName || ( IS_WHITE_LABEL ? '' : 'RightBlogger' );
	var SETTINGS_LABEL = CONFIG.settingsLabel || __( 'Settings', 'rightblogger' );

	var components = wp.components;
	var SelectControl = components.SelectControl;
	var Placeholder = components.Placeholder;
	var Spinner = components.Spinner;
	var PanelBody = components.PanelBody;
	var Notice = components.Notice;

	var BLOCK_NAME = 'rightblogger/tool-studio';
	var BLOCK_LABEL =
		CONFIG.blockLabel ||
		( BRAND ? BRAND + ' ' + __( 'Tool', 'rightblogger' ) : __( 'Embed Tool', 'rightblogger' ) );

	var KEYWORDS = [
		__( 'tool', 'rightblogger' ),
		__( 'embed', 'rightblogger' ),
		__( 'interactive', 'rightblogger' ),
		__( 'ai', 'rightblogger' ),
	];
	if ( BRAND ) {
		KEYWORDS.unshift( BRAND.toLowerCase() );
	}

	registerBlockType( BLOCK_NAME, {
		apiVersion: 3,
		title: BLOCK_LABEL,
		description: __(
			'Embed an interactive tool on this page.',
			'rightblogger'
		),
		icon: 'admin-tools',
		category: 'embed',
		keywords: KEYWORDS,
		supports: {
			html: false,
			align: [ 'wide', 'full' ],
		},
		attributes: {
			toolHash: { type: 'string', default: '' },
			toolTitle: { type: 'string', default: '' },
		},

		edit: function ( props ) {
			var attributes = props.attributes;
			var setAttributes = props.setAttributes;
			var blockProps = useBlockProps();

			var toolsState = useState( null );
			var tools = toolsState[ 0 ];
			var setTools = toolsState[ 1 ];

			var loadingState = useState( true );
			var loading = loadingState[ 0 ];
			var setLoading = loadingState[ 1 ];

			var errorState = useState( '' );
			var error = errorState[ 0 ];
			var setError = errorState[ 1 ];

			var connectedState = useState( true );
			var connected = connectedState[ 0 ];
			var setConnected = connectedState[ 1 ];

			useEffect( function () {
				var mounted = true;
				apiFetch( { path: '/rightblogger/v1/studio-tools' } )
					.then( function ( res ) {
						if ( ! mounted ) {
							return;
						}
						if ( res && res.connected === false ) {
							setConnected( false );
						}
						setTools( ( res && res.tools ) || [] );
						setLoading( false );
					} )
					.catch( function ( err ) {
						if ( ! mounted ) {
							return;
						}
						setError(
							( err && err.message ) ||
								__( 'Could not load your tools.', 'rightblogger' )
						);
						setTools( [] );
						setLoading( false );
					} );
				return function () {
					mounted = false;
				};
			}, [] );

			function buildOptions() {
				var opts = [
					{ label: __( 'Select a tool…', 'rightblogger' ), value: '' },
				];
				( tools || [] ).forEach( function ( tool ) {
					opts.push( { label: tool.title, value: tool.hash_id } );
				} );
				return opts;
			}

			function onSelect( value ) {
				var match = ( tools || [] ).filter( function ( tool ) {
					return tool.hash_id === value;
				} )[ 0 ];
				setAttributes( {
					toolHash: value,
					toolTitle: match ? match.title : '',
				} );
			}

			var selectControl = el( SelectControl, {
				label: __( 'Tool', 'rightblogger' ),
				value: attributes.toolHash,
				options: buildOptions(),
				onChange: onSelect,
				__nextHasNoMarginBottom: true,
			} );

			// Sidebar mirror so the tool can be changed after it's chosen.
			var inspector = el(
				InspectorControls,
				{},
				el(
					PanelBody,
					{ title: __( 'Tool Settings', 'rightblogger' ), initialOpen: true },
					loading ? el( Spinner, null ) : selectControl
				)
			);

			// Loading.
			if ( loading ) {
				return el(
					'div',
					blockProps,
					el(
						Placeholder,
						{ icon: 'admin-tools', label: BLOCK_LABEL },
						el( Spinner, null )
					)
				);
			}

			// Error (not connected, network issue, etc.).
			if ( error ) {
				return el(
					'div',
					blockProps,
					el(
						Placeholder,
						{ icon: 'admin-tools', label: BLOCK_LABEL },
						el(
							Notice,
							{ status: 'warning', isDismissible: false },
							error
						)
					)
				);
			}

			// Site isn't connected yet.
			if ( ! connected ) {
				return el(
					'div',
					blockProps,
					el( Placeholder, {
						icon: 'admin-tools',
						label: BLOCK_LABEL,
						instructions: sprintf(
							/* translators: %s is the brand name used for the WP Settings menu. */
							__(
								'This site is not connected yet. Connect it under Settings → %s, then reload this page.',
								'rightblogger'
							),
							SETTINGS_LABEL
						),
					} )
				);
			}

			// Connected but no tools yet.
			if ( ! tools || tools.length === 0 ) {
				return el(
					'div',
					blockProps,
					el( Placeholder, {
						icon: 'admin-tools',
						label: BLOCK_LABEL,
						instructions: __(
							'No tools found. Create a tool in your dashboard, then reload this page.',
							'rightblogger'
						),
					} )
				);
			}

			// A tool is selected — show a compact preview card.
			if ( attributes.toolHash ) {
				return el(
					'div',
					blockProps,
					inspector,
					el(
						'div',
						{
							className: 'rightblogger-tool-block-preview',
							style: {
								display: 'flex',
								alignItems: 'center',
								gap: '12px',
								padding: '16px',
								border: '1px solid #dcdcde',
								borderRadius: '8px',
								background: '#f6f7f7',
							},
						},
						el( 'span', {
							className: 'dashicons dashicons-admin-tools',
							style: { fontSize: '24px', width: '24px', height: '24px', color: '#3858e9' },
						} ),
						el(
							'div',
							{},
							el(
								'strong',
								{ style: { display: 'block' } },
								attributes.toolTitle || BLOCK_LABEL
							),
							el(
								'span',
								{ style: { color: '#646970', fontSize: '13px' } },
								__(
									'This interactive tool will appear here on the published page.',
									'rightblogger'
								)
							)
						)
					)
				);
			}

			// Connected, tools available, none chosen yet — show the picker.
			return el(
				'div',
				blockProps,
				inspector,
				el(
					Placeholder,
					{
						icon: 'admin-tools',
						label: BLOCK_LABEL,
						instructions: __(
							'Choose which tool to embed.',
							'rightblogger'
						),
					},
					selectControl
				)
			);
		},

		// Dynamic block: rendered server-side in PHP (render_studio_tool_block).
		save: function () {
			return null;
		},
	} );
} )( window.wp );
