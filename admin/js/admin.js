/**
 * Omar AI Chatbot - Admin Scripts (Vanilla JS)
 *
 * @package Omar_AI_Chatbot
 */

'use strict';

document.addEventListener( 'DOMContentLoaded', () => {
	const wrap = document.querySelector( '.oac-admin-wrap' );
	if ( ! wrap ) {
		return;
	}

	const adminConfig = window.oacAdminConfig || {};

	// 1. Tab switching.
	const tabLinks = wrap.querySelectorAll( '[data-oac-tab]' );
	const tabPanels = wrap.querySelectorAll( '[data-oac-panel]' );

	function activateTab( slug ) {
		tabLinks.forEach( ( link ) => {
			link.classList.toggle( 'nav-tab-active', link.dataset.oacTab === slug );
		} );
		tabPanels.forEach( ( panel ) => {
			panel.classList.toggle( 'is-active', panel.dataset.oacPanel === slug );
		} );
	}

	const hashTab = window.location.hash ? window.location.hash.replace( '#', '' ) : '';
	if ( hashTab && wrap.querySelector( `[data-oac-panel="${hashTab}"]` ) ) {
		activateTab( hashTab );
	}

	tabLinks.forEach( ( link ) => {
		link.addEventListener( 'click', ( event ) => {
			event.preventDefault();
			const slug = link.dataset.oacTab;
			if ( slug ) {
				activateTab( slug );
				if ( window.history && window.history.replaceState ) {
					window.history.replaceState( null, '', `#${slug}` );
				}
			}
		} );
	} );

	wrap.querySelectorAll( '[data-oac-jump-tab]' ).forEach( ( btn ) => {
		btn.addEventListener( 'click', () => {
			const target = btn.dataset.oacJumpTab;
			if ( target ) {
				activateTab( target );
			}
		} );
	} );

	// 2. API key clear checkbox behavior (OpenAI & Gemini).
	const clearPairs = [
		[ 'input[name="oac_settings[clear_api_key]"]', 'oac_api_key' ],
		[ 'input[name="oac_settings[clear_gemini_api_key]"]', 'oac_gemini_api_key' ],
	];

	clearPairs.forEach( ( [ checkboxSelector, inputId ] ) => {
		const cb = document.querySelector( checkboxSelector );
		const input = document.getElementById( inputId );
		if ( cb && input ) {
			cb.addEventListener( 'change', () => {
				input.disabled = cb.checked;
				if ( cb.checked ) {
					input.value = '';
				}
			} );
		}
	} );

	// 2b. Test Connection buttons (AJAX) with duplicate-click prevention and structured status display.
	wrap.querySelectorAll( '.oac-test-connection-btn' ).forEach( ( btn ) => {
		btn.addEventListener( 'click', async () => {
			if ( btn.dataset.oacTesting === 'true' ) {
				return;
			}

			const provider = btn.dataset.oacTestProvider;
			const resultEl = wrap.querySelector( `[data-oac-test-result="${provider}"]` );
			if ( ! provider || ! resultEl || ! adminConfig.ajaxUrl ) {
				return;
			}

			btn.dataset.oacTesting = 'true';
			btn.disabled = true;
			resultEl.classList.remove( 'is-success', 'is-error' );
			resultEl.textContent = adminConfig.i18n?.testing || 'Testing connection...';

			try {
				const formData = new FormData();
				formData.append( 'action', 'oac_test_connection' );
				formData.append( 'nonce', adminConfig.testNonce || '' );
				formData.append( 'provider', provider );

				const response = await fetch( adminConfig.ajaxUrl, {
					method: 'POST',
					credentials: 'same-origin',
					body: formData,
				} );

				let payload = null;
				try {
					payload = await response.json();
				} catch ( parseErr ) {
					payload = null;
				}

				if ( response.ok && payload?.success && payload.data ) {
					resultEl.classList.add( 'is-success' );
					resultEl.textContent = payload.data.message || ( adminConfig.i18n?.testSuccess || 'Connection successful!' );
				} else {
					resultEl.classList.add( 'is-error' );
					const errData = payload?.data || {};
					const baseMsg = errData.message || ( adminConfig.i18n?.testError || 'Connection failed.' );
					const metaParts = [];
					if ( errData.http_status ) {
						metaParts.push( `HTTP ${errData.http_status}` );
					}
					if ( errData.code ) {
						metaParts.push( String( errData.code ) );
					}
					if ( errData.model ) {
						metaParts.push( String( errData.model ) );
					}
					resultEl.textContent = metaParts.length ? `${baseMsg} (${metaParts.join( ' | ' )})` : baseMsg;
				}
			} catch ( err ) {
				resultEl.classList.add( 'is-error' );
				resultEl.textContent = adminConfig.i18n?.testError || 'Connection failed.';
			} finally {
				btn.dataset.oacTesting = 'false';
				btn.disabled = false;
			}
		} );
	} );

	// 3. Display scope conditional rows.
	const scopeSelect = document.getElementById( 'oac_display_scope' );
	const scopeRows = wrap.querySelectorAll( '.oac-scope-row' );

	function updateScopeRows() {
		if ( ! scopeSelect ) {
			return;
		}
		const val = scopeSelect.value;
		scopeRows.forEach( ( row ) => {
			row.style.display = row.dataset.oacScope === val ? '' : 'none';
		} );
	}

	if ( scopeSelect ) {
		updateScopeRows();
		scopeSelect.addEventListener( 'change', updateScopeRows );
	}

	// 4. WordPress Media Library picker for Avatar / Logo.
	const selectAvatarBtn = document.getElementById( 'oac_select_avatar' );
	const removeAvatarBtn = document.getElementById( 'oac_remove_avatar' );
	const avatarIdInput = document.getElementById( 'oac_avatar_id' );
	const avatarThumb = document.getElementById( 'oac_avatar_preview' );
	const previewAvatar = document.getElementById( 'oac-preview-avatar' );

	function setAvatar( id, url ) {
		if ( avatarIdInput ) {
			avatarIdInput.value = id ? String( id ) : '0';
		}
		if ( avatarThumb ) {
			avatarThumb.src = url || '';
			avatarThumb.hidden = ! url;
		}
		if ( previewAvatar ) {
			previewAvatar.src = url || '';
			previewAvatar.hidden = ! url;
		}
		if ( removeAvatarBtn ) {
			removeAvatarBtn.hidden = ! url;
		}
	}

	if ( selectAvatarBtn && typeof window.wp !== 'undefined' && window.wp.media ) {
		let mediaFrame = null;
		selectAvatarBtn.addEventListener( 'click', ( event ) => {
			event.preventDefault();
			if ( mediaFrame ) {
				mediaFrame.open();
				return;
			}
			mediaFrame = window.wp.media( {
				title: adminConfig.i18n?.mediaTitle || 'Select Image',
				button: { text: adminConfig.i18n?.mediaButton || 'Use Image' },
				multiple: false,
				library: { type: 'image' },
			} );
			mediaFrame.on( 'select', () => {
				const attachment = mediaFrame.state().get( 'selection' ).first().toJSON();
				const thumbUrl = attachment.sizes?.thumbnail?.url || attachment.url || '';
				setAvatar( attachment.id, thumbUrl );
			} );
			mediaFrame.open();
		} );
	}

	if ( removeAvatarBtn ) {
		removeAvatarBtn.addEventListener( 'click', ( event ) => {
			event.preventDefault();
			setAvatar( 0, '' );
		} );
	}

	// 5. Real-time Live Preview (Desktop / Mobile).
	const previewStage = document.getElementById( 'oac-live-preview-stage' );
	const previewWidget = document.getElementById( 'oac-preview-widget' );
	const previewWindow = document.getElementById( 'oac-preview-window' );
	const previewTitle = document.getElementById( 'oac-preview-title' );
	const previewSubtitle = document.getElementById( 'oac-preview-subtitle' );
	const previewWelcome = document.getElementById( 'oac-preview-welcome' );
	const previewInput = document.getElementById( 'oac-preview-input' );
	const previewSend = document.getElementById( 'oac-preview-send' );
	const previewBranding = document.getElementById( 'oac-preview-branding' );
	const previewLauncher = document.getElementById( 'oac-preview-launcher' );

	const iconSvgs = {
		chat: '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path></svg>',
		message: '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z"></path></svg>',
		sparkles: '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 3l1.912 5.813a2 2 0 0 0 1.275 1.275L21 12l-5.813 1.912a2 2 0 0 0-1.275 1.275L12 21l-1.912-5.813a2 2 0 0 0-1.275-1.275L3 12l5.813-1.912a2 2 0 0 0 1.275-1.275L12 3z"></path></svg>',
		help: '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"></circle><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"></path><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>',
	};

	function updateLivePreview() {
		if ( ! previewWindow || ! previewWidget || ! previewLauncher ) {
			return;
		}

		const titleInput = document.getElementById( 'oac_chatbot_title' );
		const bizNameInput = document.getElementById( 'oac_business_name' );
		const subtitleInput = document.getElementById( 'oac_chatbot_subtitle' );
		const welcomeInput = document.getElementById( 'oac_welcome_message' );
		const placeholderInput = document.getElementById( 'oac_input_placeholder' );
		const positionInput = document.getElementById( 'oac_position' );
		const iconInput = document.getElementById( 'oac_launcher_icon' );
		const primaryInput = document.getElementById( 'oac_primary_color' );
		const launcherColorInput = document.getElementById( 'oac_launcher_color' );
		const windowBgInput = document.getElementById( 'oac_window_bg_color' );
		const userBubbleInput = document.getElementById( 'oac_user_bubble_color' );
		const assistantBubbleInput = document.getElementById( 'oac_assistant_bubble_color' );
		const textColorInput = document.getElementById( 'oac_text_color' );
		const radiusInput = document.getElementById( 'oac_border_radius' );
		const widthInput = document.getElementById( 'oac_window_width' );
		const heightInput = document.getElementById( 'oac_window_height' );
		const launcherSizeInput = document.getElementById( 'oac_launcher_size' );
		const brandingInput = document.getElementById( 'oac_show_branding' );

		const effectiveTitle = ( titleInput?.value.trim() ) || ( bizNameInput?.value.trim() ) || ( adminConfig.i18n?.defaultTitle || 'AI Support' );
		if ( previewTitle ) {
			previewTitle.textContent = effectiveTitle;
		}
		if ( previewSubtitle && subtitleInput ) {
			previewSubtitle.textContent = subtitleInput.value.trim() || 'Online';
		}
		if ( previewWelcome && welcomeInput ) {
			previewWelcome.textContent = welcomeInput.value || 'Hello!';
		}
		if ( previewInput && placeholderInput ) {
			previewInput.placeholder = placeholderInput.value || 'Type your message...';
		}

		if ( positionInput ) {
			previewWidget.classList.remove( 'oac-pos-bottom-right', 'oac-pos-bottom-left' );
			previewWidget.classList.add( `oac-pos-${positionInput.value}` );
		}

		if ( iconInput ) {
			previewLauncher.innerHTML = iconSvgs[ iconInput.value ] || iconSvgs.chat;
		}

		if ( windowBgInput ) {
			previewWindow.style.backgroundColor = windowBgInput.value;
		}
		if ( textColorInput ) {
			previewWindow.style.color = textColorInput.value;
		}
		if ( radiusInput ) {
			previewWindow.style.borderRadius = `${radiusInput.value}px`;
		}
		if ( widthInput && previewStage && ! previewStage.classList.contains( 'is-mobile' ) ) {
			const scaledWidth = Math.min( Number( widthInput.value ) || 380, 390 );
			previewWindow.style.width = `${scaledWidth}px`;
		}
		if ( heightInput ) {
			const scaledHeight = Math.min( Number( heightInput.value ) || 560, 410 );
			previewWindow.style.height = `${scaledHeight}px`;
		}
		if ( launcherColorInput ) {
			previewLauncher.style.backgroundColor = launcherColorInput.value;
		}
		if ( launcherSizeInput ) {
			const size = Math.max( 44, Math.min( 80, Number( launcherSizeInput.value ) || 56 ) );
			previewLauncher.style.width = `${size}px`;
			previewLauncher.style.height = `${size}px`;
		}
		if ( previewSend && primaryInput ) {
			previewSend.style.backgroundColor = primaryInput.value;
		}

		const userBubble = previewWindow.querySelector( '.oac-preview-bubble.is-user' );
		if ( userBubble && userBubbleInput ) {
			userBubble.style.backgroundColor = userBubbleInput.value;
		}
		if ( previewWelcome && assistantBubbleInput ) {
			previewWelcome.style.backgroundColor = assistantBubbleInput.value;
		}
		if ( previewBranding && brandingInput ) {
			previewBranding.hidden = ! brandingInput.checked;
		}
	}

	wrap.querySelectorAll( '[data-oac-preview]' ).forEach( ( el ) => {
		el.addEventListener( 'input', updateLivePreview );
		el.addEventListener( 'change', updateLivePreview );
	} );

	wrap.querySelectorAll( '[data-oac-viewport]' ).forEach( ( btn ) => {
		btn.addEventListener( 'click', () => {
			wrap.querySelectorAll( '[data-oac-viewport]' ).forEach( ( b ) => b.classList.remove( 'is-active' ) );
			btn.classList.add( 'is-active' );
			if ( previewStage ) {
				const isMobile = btn.dataset.oacViewport === 'mobile';
				previewStage.classList.toggle( 'is-mobile', isMobile );
				previewStage.classList.toggle( 'is-desktop', ! isMobile );
				if ( isMobile && previewWindow ) {
					previewWindow.style.width = '100%';
				} else {
					updateLivePreview();
				}
			}
		} );
	} );

	// 6. Restore Default Appearance button.
	const restoreBtn = document.getElementById( 'oac-restore-appearance' );
	if ( restoreBtn && adminConfig.appearanceDefaults ) {
		restoreBtn.addEventListener( 'click', () => {
			const defs = adminConfig.appearanceDefaults;
			const map = {
				oac_chatbot_title: defs.chatbot_title,
				oac_chatbot_subtitle: defs.chatbot_subtitle,
				oac_launcher_icon: defs.launcher_icon,
				oac_launcher_color: defs.launcher_color,
				oac_window_bg_color: defs.window_bg_color,
				oac_primary_color: defs.primary_color,
				oac_user_bubble_color: defs.user_bubble_color,
				oac_assistant_bubble_color: defs.assistant_bubble_color,
				oac_text_color: defs.text_color,
				oac_border_radius: defs.border_radius,
				oac_window_width: defs.window_width,
				oac_window_height: defs.window_height,
				oac_launcher_size: defs.launcher_size,
				oac_position: defs.position,
			};

			Object.entries( map ).forEach( ( [ id, val ] ) => {
				const input = document.getElementById( id );
				if ( input ) {
					input.value = String( val );
				}
			} );

			const brandingCheckbox = document.getElementById( 'oac_show_branding' );
			if ( brandingCheckbox ) {
				brandingCheckbox.checked = Boolean( defs.show_branding );
			}

			setAvatar( 0, '' );
			updateLivePreview();
		} );
	}

	updateLivePreview();
} );
