/**
 * Omar AI Chatbot - Public Scripts (Vanilla JS)
 *
 * @package Omar_AI_Chatbot
 */

'use strict';

document.addEventListener( 'DOMContentLoaded', () => {
	if ( typeof window.oacChatbotConfig === 'undefined' ) {
		return;
	}

	const config = window.oacChatbotConfig;
	const roots = document.querySelectorAll( '.oac-chatbot' );

	if ( ! roots.length ) {
		return;
	}

	const maxHistoryItems = Number( config.maxHistoryItems ) || 12;

	/**
	 * Safely render inline Markdown (**bold**, *italic*, `code`, [label](https://...))
	 * using DOM text nodes only (zero innerHTML).
	 *
	 * @param {string} text
	 * @returns {DocumentFragment}
	 */
	function renderInlineMarkdown( text ) {
		const fragment = document.createDocumentFragment();
		const tokenRegex = /(\*\*[^*]+\*\*|\*[^*]+\*|`[^`]+`|\[[^\]]+\]\([^)]+\))/g;
		let lastIndex = 0;
		let match;

		while ( ( match = tokenRegex.exec( text ) ) !== null ) {
			if ( match.index > lastIndex ) {
				fragment.appendChild( document.createTextNode( text.slice( lastIndex, match.index ) ) );
			}

			const token = match[ 0 ];

			if ( token.startsWith( '**' ) && token.endsWith( '**' ) ) {
				const strong = document.createElement( 'strong' );
				strong.textContent = token.slice( 2, -2 );
				fragment.appendChild( strong );
			} else if ( token.startsWith( '*' ) && token.endsWith( '*' ) ) {
				const em = document.createElement( 'em' );
				em.textContent = token.slice( 1, -1 );
				fragment.appendChild( em );
			} else if ( token.startsWith( '`' ) && token.endsWith( '`' ) ) {
				const code = document.createElement( 'code' );
				code.textContent = token.slice( 1, -1 );
				fragment.appendChild( code );
			} else if ( token.startsWith( '[' ) ) {
				const linkMatch = /^\[([^\]]+)\]\(([^)]+)\)$/.exec( token );
				if ( linkMatch ) {
					const label = linkMatch[ 1 ];
					const rawUrl = linkMatch[ 2 ].trim();
					let safeHref = null;

					try {
						const parsed = new URL( rawUrl, window.location.origin );
						if ( parsed.protocol === 'http:' || parsed.protocol === 'https:' ) {
							safeHref = parsed.href;
						}
					} catch ( e ) {
						safeHref = null;
					}

					if ( safeHref ) {
						const anchor = document.createElement( 'a' );
						anchor.href = safeHref;
						anchor.target = '_blank';
						anchor.rel = 'noopener noreferrer';
						anchor.textContent = label;
						fragment.appendChild( anchor );
					} else {
						fragment.appendChild( document.createTextNode( label ) );
					}
				} else {
					fragment.appendChild( document.createTextNode( token ) );
				}
			}

			lastIndex = tokenRegex.lastIndex;
		}

		if ( lastIndex < text.length ) {
			fragment.appendChild( document.createTextNode( text.slice( lastIndex ) ) );
		}

		return fragment;
	}

	/**
	 * Safely render block-level Markdown into DOM elements without innerHTML.
	 *
	 * @param {string} markdown
	 * @returns {DocumentFragment}
	 */
	function renderSafeMarkdown( markdown ) {
		const fragment = document.createDocumentFragment();
		const normalized = String( markdown ).replace( /\r\n?/g, '\n' );
		const segments = normalized.split( /(```[\s\S]*?```)/g );

		segments.forEach( ( segment ) => {
			if ( ! segment ) {
				return;
			}

			if ( segment.startsWith( '```' ) && segment.endsWith( '```' ) ) {
				const pre = document.createElement( 'pre' );
				const code = document.createElement( 'code' );
				const inner = segment.slice( 3, -3 ).replace( /^[a-zA-Z0-9_-]+\n/, '' );
				code.textContent = inner.trim();
				pre.appendChild( code );
				fragment.appendChild( pre );
				return;
			}

			const lines = segment.split( '\n' );
			let currentList = null;
			let currentListTag = null;
			let paragraphLines = [];

			const flushParagraph = () => {
				if ( paragraphLines.length === 0 ) {
					return;
				}
				const p = document.createElement( 'p' );
				paragraphLines.forEach( ( line, idx ) => {
					if ( idx > 0 ) {
						p.appendChild( document.createElement( 'br' ) );
					}
					p.appendChild( renderInlineMarkdown( line ) );
				} );
				fragment.appendChild( p );
				paragraphLines = [];
			};

			const flushList = () => {
				if ( currentList ) {
					fragment.appendChild( currentList );
					currentList = null;
					currentListTag = null;
				}
			};

			lines.forEach( ( line ) => {
				const trimmed = line.trim();
				const ulMatch = /^[-*]\s+(.+)$/.exec( trimmed );
				const olMatch = /^\d+\.\s+(.+)$/.exec( trimmed );

				if ( '' === trimmed ) {
					flushParagraph();
					flushList();
				} else if ( ulMatch ) {
					flushParagraph();
					if ( currentListTag !== 'ul' ) {
						flushList();
						currentListTag = 'ul';
						currentList = document.createElement( 'ul' );
					}
					const li = document.createElement( 'li' );
					li.appendChild( renderInlineMarkdown( ulMatch[ 1 ] ) );
					currentList.appendChild( li );
				} else if ( olMatch ) {
					flushParagraph();
					if ( currentListTag !== 'ol' ) {
						flushList();
						currentListTag = 'ol';
						currentList = document.createElement( 'ol' );
					}
					const li = document.createElement( 'li' );
					li.appendChild( renderInlineMarkdown( olMatch[ 1 ] ) );
					currentList.appendChild( li );
				} else {
					flushList();
					const headingMatch = /^#{1,3}\s+(.+)$/.exec( trimmed );
					if ( headingMatch ) {
						flushParagraph();
						const p = document.createElement( 'p' );
						const strong = document.createElement( 'strong' );
						strong.appendChild( renderInlineMarkdown( headingMatch[ 1 ] ) );
						p.appendChild( strong );
						fragment.appendChild( p );
					} else {
						paragraphLines.push( line );
					}
				}
			} );

			flushParagraph();
			flushList();
		} );

		return fragment;
	}

	/**
	 * Initialize a single chatbot shortcode instance.
	 *
	 * @param {HTMLElement} root
	 */
	function initChatbotInstance( root ) {
		if ( root.dataset.oacInitialized === 'true' ) {
			return;
		}
		root.dataset.oacInitialized = 'true';

		const launcherBtn = root.querySelector( '[data-oac-role="launcher"]' );
		const chatWindow = root.querySelector( '[data-oac-role="window"]' );
		const closeBtn = root.querySelector( '[data-oac-role="close"]' );
		const messagesEl = root.querySelector( '[data-oac-role="messages"]' );
		const typingEl = root.querySelector( '[data-oac-role="typing"]' );
		const errorEl = root.querySelector( '[data-oac-role="error"]' );
		const formEl = root.querySelector( '[data-oac-role="form"]' );
		const inputEl = root.querySelector( '[data-oac-role="input"]' );
		const sendBtn = root.querySelector( '[data-oac-role="send"]' );

		if ( ! launcherBtn || ! chatWindow || ! closeBtn || ! messagesEl || ! typingEl || ! errorEl || ! formEl || ! inputEl || ! sendBtn ) {
			return;
		}

		let isOpen = false;
		let isLoading = false;
		const conversationHistory = [];
		const welcomeMessage = root.dataset.welcomeMessage || '';

		function appendMessage( role, content ) {
			const wrapper = document.createElement( 'div' );
			wrapper.className = `oac-message oac-message--${role}`;

			const bubble = document.createElement( 'div' );
			bubble.className = 'oac-bubble';

			if ( role === 'user' ) {
				bubble.textContent = content;
			} else {
				bubble.appendChild( renderSafeMarkdown( content ) );
			}

			wrapper.appendChild( bubble );
			messagesEl.appendChild( wrapper );
			messagesEl.scrollTop = messagesEl.scrollHeight;
		}

		function showError( message ) {
			errorEl.textContent = message;
			errorEl.hidden = false;
		}

		function clearError() {
			errorEl.textContent = '';
			errorEl.hidden = true;
		}

		function setLoadingState( loading ) {
			isLoading = loading;
			inputEl.disabled = loading;
			sendBtn.disabled = loading;
			typingEl.hidden = ! loading;

			if ( loading ) {
				messagesEl.scrollTop = messagesEl.scrollHeight;
			} else {
				inputEl.focus();
			}
		}

		function autoResizeInput() {
			inputEl.style.height = 'auto';
			inputEl.style.height = `${Math.min( inputEl.scrollHeight, 112 )}px`;
		}

		function openChat() {
			if ( isOpen ) {
				return;
			}
			isOpen = true;
			chatWindow.hidden = false;
			launcherBtn.setAttribute( 'aria-expanded', 'true' );
			launcherBtn.setAttribute( 'aria-label', config.i18n?.closeLabel || 'Close chat assistant' );

			window.requestAnimationFrame( () => {
				chatWindow.classList.add( 'is-open' );
				inputEl.focus();
			} );
		}

		function closeChat() {
			if ( ! isOpen ) {
				return;
			}
			isOpen = false;
			chatWindow.classList.remove( 'is-open' );
			launcherBtn.setAttribute( 'aria-expanded', 'false' );
			launcherBtn.setAttribute( 'aria-label', config.i18n?.openLabel || 'Open chat assistant' );
			chatWindow.hidden = true;
			launcherBtn.focus();
		}

		async function sendMessage() {
			if ( isLoading ) {
				return;
			}

			const message = inputEl.value.trim();
			if ( ! message ) {
				showError( config.i18n?.emptyError || 'Please enter a message before sending.' );
				return;
			}

			clearError();
			appendMessage( 'user', message );

			const historyPayload = conversationHistory.slice( -maxHistoryItems );

			inputEl.value = '';
			autoResizeInput();
			setLoadingState( true );

			const headers = {
				'Content-Type': 'application/json',
			};

			if ( config.nonce ) {
				headers[ 'X-WP-Nonce' ] = config.nonce;
			}

			try {
				const response = await fetch( config.restUrl, {
					method: 'POST',
					headers,
					credentials: 'same-origin',
					body: JSON.stringify( {
						message,
						history: historyPayload,
					} ),
				} );

				let payload = null;
				try {
					payload = await response.json();
				} catch ( parseErr ) {
					payload = null;
				}

				if ( ! response.ok || ! payload || ! payload.success || ! payload.data?.reply ) {
					let serverMessage = payload && typeof payload.message === 'string'
						? payload.message
						: ( config.i18n?.genericError || 'Something went wrong. Please try again.' );

					// Admin-only safe debug info (only returned by server to manage_options users when debug mode is enabled).
					const dbg = payload?.data?.oac_debug;
					if ( dbg && typeof dbg === 'object' ) {
						const parts = [];
						if ( dbg.http_status ) {
							parts.push( `HTTP ${dbg.http_status}` );
						}
						if ( dbg.openai_code ) {
							parts.push( String( dbg.openai_code ) );
						} else if ( dbg.openai_type ) {
							parts.push( String( dbg.openai_type ) );
						}
						if ( parts.length ) {
							serverMessage += ` [Admin Debug: ${parts.join( ' | ' )}]`;
						}
					}

					showError( serverMessage );
					return;
				}

				const reply = String( payload.data.reply );
				appendMessage( 'assistant', reply );

				conversationHistory.push( { role: 'user', content: message } );
				conversationHistory.push( { role: 'assistant', content: reply } );

				if ( conversationHistory.length > maxHistoryItems ) {
					conversationHistory.splice( 0, conversationHistory.length - maxHistoryItems );
				}
			} catch ( networkErr ) {
				showError( config.i18n?.networkError || 'Network error. Please check your connection and try again.' );
			} finally {
				setLoadingState( false );
			}
		}

		if ( welcomeMessage ) {
			appendMessage( 'assistant', welcomeMessage );
		}

		launcherBtn.addEventListener( 'click', () => {
			if ( isOpen ) {
				closeChat();
			} else {
				openChat();
			}
		} );

		closeBtn.addEventListener( 'click', closeChat );

		document.addEventListener( 'keydown', ( event ) => {
			if ( event.key === 'Escape' && isOpen ) {
				closeChat();
			}
		} );

		inputEl.addEventListener( 'input', autoResizeInput );

		inputEl.addEventListener( 'keydown', ( event ) => {
			if ( event.key === 'Enter' && ! event.shiftKey ) {
				event.preventDefault();
				sendMessage();
			}
		} );

		formEl.addEventListener( 'submit', ( event ) => {
			event.preventDefault();
			sendMessage();
		} );
	}

	roots.forEach( initChatbotInstance );
} );
