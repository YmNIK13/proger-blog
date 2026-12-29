const globals = require( 'globals' );
const defaultConfig = require( '@wordpress/scripts/config/eslint.config.cjs' );

module.exports = [
	...defaultConfig,
	{
		files: [ 'src/**/*.js' ],
		languageOptions: { globals: globals.browser },
		settings: {
			// Provided by WordPress at runtime, extracted from the bundle at build time.
			'import/core-modules': [
				'@wordpress/block-editor',
				'@wordpress/blocks',
				'@wordpress/components',
				'@wordpress/i18n',
			],
		},
	},
];
