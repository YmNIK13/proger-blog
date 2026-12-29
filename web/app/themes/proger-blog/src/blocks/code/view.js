// Prism ships with the theme (build/vendor/prism): no third-party origin runs
// code on the site. The path is resolved from this script's own URL.
const PRISM_BASE = new URL(
	'../../vendor/prism/',
	document.currentScript?.src ?? window.location.href
).href;
const CODE_BLOCK_SELECTOR = '.proger-code';
const COPY_RESET_DELAY = 2000;

// Language => components it needs, generated from prismjs in webpack.config.js.
/* global PRISM_DEPENDENCIES */
const LANG_DEPS = PRISM_DEPENDENCIES;

// One promise per file: blocks initialise in parallel, and loading the core twice
// would replace window.Prism together with the languages added to it.
const loadedScripts = new Map();
const loadScript = ( src ) => {
	if ( ! loadedScripts.has( src ) ) {
		loadedScripts.set(
			src,
			new Promise( ( resolve, reject ) => {
				const s = document.createElement( 'script' );
				s.src = src;
				s.async = false;
				s.onload = resolve;
				s.onerror = reject;
				document.head.appendChild( s );
			} )
		);
	}
	return loadedScripts.get( src );
};

async function ensurePrism() {
	if ( ! window.Prism ) {
		// Blocks are highlighted one by one below, not by Prism itself.
		window.Prism = { manual: true };
	}

	await loadScript( `${ PRISM_BASE }prism.min.js` );
	return window.Prism;
}

async function ensureLanguage( lang ) {
	if ( ! lang || lang === 'plaintext' ) {
		return;
	}

	const Prism = await ensurePrism();
	for ( const dep of LANG_DEPS[ lang ] ?? [] ) {
		await ensureLanguage( dep );
	}
	if ( ! Prism.languages[ lang ] ) {
		await loadScript( `${ PRISM_BASE }components/prism-${ lang }.min.js` );
	}
}

async function copyText( text ) {
	if ( navigator.clipboard?.writeText ) {
		await navigator.clipboard.writeText( text );
		return;
	}

	const textarea = document.createElement( 'textarea' );
	textarea.value = text;
	textarea.setAttribute( 'readonly', '' );
	textarea.style.position = 'absolute';
	textarea.style.left = '-9999px';
	document.body.appendChild( textarea );
	textarea.select();
	document.execCommand( 'copy' );
	textarea.remove();
}

function setCopyState( button, label, stateClass ) {
	const root = button.closest( CODE_BLOCK_SELECTOR );
	const labelNode = button.querySelector( '.proger-code__copy-label' );
	const defaultLabel = button.dataset.copyDefaultLabel || 'Copy';

	root?.classList.remove( 'is-copied', 'is-error' );
	if ( stateClass ) {
		root?.classList.add( stateClass );
	}

	if ( labelNode ) {
		labelNode.textContent = label;
	}

	button.setAttribute( 'aria-label', label );

	window.setTimeout( () => {
		root?.classList.remove( 'is-copied', 'is-error' );
		if ( labelNode ) {
			labelNode.textContent = defaultLabel;
		}
		button.setAttribute( 'aria-label', defaultLabel );
	}, COPY_RESET_DELAY );
}

async function highlightBlock( root ) {
	if (
		! ( root instanceof HTMLElement ) ||
		root.dataset.highlighted === 'true'
	) {
		return;
	}

	root.dataset.highlighted = 'true';

	const lang = ( root.dataset.language ?? 'plaintext' ).toLowerCase();
	if ( lang === 'plaintext' || ! /^[a-z0-9-]+$/.test( lang ) ) {
		return;
	}

	try {
		await ensureLanguage( lang );
	} catch {
		return; // Unknown language: the code stays readable without colours.
	}

	const codeElement = root.querySelector( 'code' );
	if ( codeElement && window.Prism?.languages?.[ lang ] ) {
		window.Prism.highlightElement( codeElement );
	}
}

function bindCodeBlock( root ) {
	if (
		! ( root instanceof HTMLElement ) ||
		root.dataset.codeReady === 'true'
	) {
		return;
	}

	root.dataset.codeReady = 'true';

	const copyButton = root.querySelector( '.proger-code__copy' );
	if ( copyButton instanceof HTMLButtonElement ) {
		copyButton.addEventListener( 'click', async ( event ) => {
			event.preventDefault();

			const code = root.querySelector( 'code' )?.innerText ?? '';
			const successLabel =
				copyButton.dataset.copySuccessLabel || 'Скопійовано';
			const errorLabel = copyButton.dataset.copyErrorLabel || 'Помилка';

			try {
				await copyText( code );
				setCopyState( copyButton, successLabel, 'is-copied' );
			} catch {
				setCopyState( copyButton, errorLabel, 'is-error' );
			}
		} );
	}

	void highlightBlock( root );
}

function initCodeBlocks() {
	document.querySelectorAll( CODE_BLOCK_SELECTOR ).forEach( bindCodeBlock );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', initCodeBlocks, {
		once: true,
	} );
} else {
	initCodeBlocks();
}
