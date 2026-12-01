/* TropShip for WooCommerce: the TropShip screen (WooCommerce → TropShip). Plain JS, no build step.
 * It asks this shop's own WordPress (admin-ajax), which asks TropShip: the shop's key never comes here. */
( function () {
	'use strict';
	const { __, sprintf, _n } = wp.i18n;
	const cfg = window.tropshipWC || {};
	const app = document.getElementById( 'tropship-wc-app' );
	if ( ! app ) {
		return;
	}
	const esc = ( s ) => String( s ?? '' ).replace( /[&<>"']/g, ( c ) => ( { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' } )[ c ] );
	const money = ( n ) => ( n === null || n === undefined || n === '' ? '–' : '£' + Number( n ).toFixed( 2 ) );
	const when = ( iso ) => ( iso ? new Date( iso ).toLocaleString( 'en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' } ) : '–' );
	const day = ( iso ) => ( iso ? new Date( iso ).toLocaleDateString( 'en-GB', { day: 'numeric', month: 'long', year: 'numeric' } ) : '' );
	const TABS = [
		[ 'setup', __( 'Set-up', 'tropship-for-woocommerce' ) ],
		[ 'products', __( 'Products', 'tropship-for-woocommerce' ) ],
		[ 'settings', __( 'Pricing & settings', 'tropship-for-woocommerce' ) ],
		[ 'orders', __( 'Orders', 'tropship-for-woocommerce' ) ],
		[ 'plan', __( 'Plan', 'tropship-for-woocommerce' ) ],
	];

	let state = null;
	let tab = TABS.some( ( t ) => t[ 0 ] === cfg.tab ) ? cfg.tab : 'setup';
	let connected = !! cfg.connected;
	let notice = null; // { text, bad }
	let syncing = null; // text while the shop is being updated
	let brands = null;
	let fam = { brand: '', search: '', offset: 0, total: 0, items: [] };
	let orders = { offset: 0, total: 0, items: null };
	let changingLogin = false;
	const PAGE = 50;

	// ------------------------------------------------------------------------------------------
	// Talking to the shop's own WordPress
	// ------------------------------------------------------------------------------------------
	async function ajax( action, data = {} ) {
		const body = new FormData();
		body.append( 'action', action );
		body.append( 'nonce', cfg.nonce );
		Object.entries( data ).forEach( ( [ k, v ] ) => body.append( k, v ) );
		let res;
		try {
			res = await fetch( cfg.ajax, { method: 'POST', body, credentials: 'same-origin' } );
		} catch ( e ) {
			throw new Error( __( "Couldn't reach your shop. Check your connection and try again.", 'tropship-for-woocommerce' ) );
		}
		const json = await res.json().catch( () => null );
		if ( ! json || ! json.success ) {
			if ( json && json.data && json.data.reconnect ) {
				connected = false;
				state = null;
			}
			throw new Error( ( json && json.data && json.data.message ) || __( 'Something went wrong. Please try again.', 'tropship-for-woocommerce' ) );
		}
		return json.data;
	}
	const call = ( route, payload = {} ) => ajax( 'tropship_wc_call', { route, payload: JSON.stringify( payload ) } );

	function say( text, bad = false ) {
		notice = text ? { text, bad } : null;
		render();
	}

	async function busy( button, fn ) {
		const label = button ? button.textContent : '';
		if ( button ) {
			button.disabled = true;
			button.textContent = __( 'Working…', 'tropship-for-woocommerce' );
		}
		try {
			await fn();
		} catch ( e ) {
			say( e.message, true );
		} finally {
			if ( button && document.body.contains( button ) ) {
				button.disabled = false;
				button.textContent = label;
			}
		}
	}

	async function loadState() {
		state = await call( 'state' );
		return state;
	}

	/** Fetch from TropShip until the shop is up to date (products written, stock set, photos in). */
	async function updateShop() {
		for ( let i = 0; i < 60; i++ ) {
			const r = await ajax( 'tropship_wc_fetch' );
			const left = ( r.waiting?.products || 0 ) + ( r.waiting?.photos || 0 );
			syncing = r.more
				? ( left
					? sprintf( /* translators: %d: how many products are left */ _n( 'Updating your shop… %d product to go', 'Updating your shop… %d products to go', left, 'tropship-for-woocommerce' ), left )
					: __( 'Updating your shop…', 'tropship-for-woocommerce' ) )
				: null;
			render();
			if ( ! r.more ) {
				break;
			}
		}
		syncing = null;
		await loadState().catch( () => {} );
		render();
	}

	// ------------------------------------------------------------------------------------------
	// Drawing
	// ------------------------------------------------------------------------------------------
	function render() {
		if ( ! connected ) {
			app.innerHTML = connectCard();
			return wire();
		}
		if ( ! state ) {
			app.innerHTML = `<p>${ esc( __( 'Loading…', 'tropship-for-woocommerce' ) ) }</p>`;
			return;
		}
		const s = state.store;
		const notes = [];
		if ( state.orders.needs_attention > 0 ) {
			notes.push( [ 'bad', sprintf( /* translators: %d: number of orders */ _n( '%d order needs you.', '%d orders need you.', state.orders.needs_attention, 'tropship-for-woocommerce' ), state.orders.needs_attention ) + ` <a href="#" data-tab="orders">${ esc( __( 'See orders', 'tropship-for-woocommerce' ) ) }</a>` ] );
		}
		if ( s.mode === 'live' && ! s.plan_ok ) {
			notes.push( [ 'bad', __( "Your TropShip plan isn't active, so your TropShip products are drafts and orders are waiting.", 'tropship-for-woocommerce' ) + ` <a href="#" data-tab="plan">${ esc( __( 'See your plan', 'tropship-for-woocommerce' ) ) }</a>` ] );
		} else if ( s.plan_status === 'past_due' ) {
			notes.push( [ 'bad', sprintf( /* translators: %s: a date */ __( "Your plan's last payment didn't go through. Update your card by %s to keep selling.", 'tropship-for-woocommerce' ), day( state.plan_grace_until ) ) + ` <a href="#" data-tab="plan">${ esc( __( 'See your plan', 'tropship-for-woocommerce' ) ) }</a>` ] );
		} else if ( s.plan_ok && s.plan_cancel_at_period_end ) {
			notes.push( [ '', sprintf( /* translators: %s: a date */ __( 'Your plan is set to end on %s.', 'tropship-for-woocommerce' ), day( s.plan_period_end || s.plan_trial_end ) ) + ` <a href="#" data-tab="plan">${ esc( __( 'Keep it going', 'tropship-for-woocommerce' ) ) }</a>` ] );
		}
		if ( s.mode === 'live' && s.selling_paused ) {
			notes.push( [ '', __( 'Selling is paused: your TropShip products are drafts, and orders wait until you resume.', 'tropship-for-woocommerce' ) ] );
		}
		if ( s.currency && s.currency !== 'GBP' ) {
			notes.push( [ 'bad', sprintf( /* translators: %s: a currency code */ __( 'Your shop sells in %s. TropShip prices are in pounds, so selling is paused.', 'tropship-for-woocommerce' ), esc( s.currency ) ) ] );
		}
		if ( state.check_only ) {
			notes.push( [ '', __( "This TropShip login is check-only, so Tropicana Wholesale only checks this shop's orders. Nothing is ever ordered.", 'tropship-for-woocommerce' ) ] );
		}
		app.innerHTML =
			( notice ? `<div class="notice ${ notice.bad ? 'notice-error' : 'notice-success' } inline"><p>${ esc( notice.text ) } <a href="#" data-action="dismiss">${ esc( __( 'Dismiss', 'tropship-for-woocommerce' ) ) }</a></p></div>` : '' ) +
			notes.map( ( [ k, h ] ) => `<div class="notice ${ k === 'bad' ? 'notice-warning' : 'notice-info' } inline"><p>${ h }</p></div>` ).join( '' ) +
			( syncing ? `<div class="notice notice-info inline tropship-wc-syncing"><p><span class="spinner is-active"></span>${ esc( syncing ) }</p></div>` : '' ) +
			`<nav class="nav-tab-wrapper">${ TABS.map( ( [ id, label ] ) => `<a href="#" class="nav-tab ${ id === tab ? 'nav-tab-active' : '' }" data-tab="${ id }">${ esc( label ) }</a>` ).join( '' ) }</nav>` +
			`<div class="tropship-wc-panel">${ { setup: setupTab, products: productsTab, settings: settingsTab, orders: ordersTab, plan: planTab }[ tab ]() }</div>`;
		wire();
	}

	function connectCard() {
		return (
			( notice ? `<div class="notice ${ notice.bad ? 'notice-error' : 'notice-success' } inline"><p>${ esc( notice.text ) }</p></div>` : '' ) +
			`<div class="card tropship-wc-card">
				<h2>${ esc( __( 'Sell Tropicana Wholesale\'s range from your shop', 'tropship-for-woocommerce' ) ) }</h2>
				<p>${ esc( __( 'TropShip adds the Tropicana Wholesale products you choose to your WooCommerce shop, keeps their prices and stock right, and sends the Tropicana Wholesale items in each paid order to TropShip. Tropicana Wholesale delivers to your customer, next working day by DPD.', 'tropship-for-woocommerce' ) ) }</p>
				<p>${ esc( __( "You'll need a TropShip (dropshipping) account with Tropicana Wholesale and its API login.", 'tropship-for-woocommerce' ) ) } <a href="${ esc( cfg.tropicanaUrl ) }" target="_blank" rel="noopener">${ esc( __( 'Tropicana Wholesale', 'tropship-for-woocommerce' ) ) }</a></p>
				<p class="description">${ sprintf(
					/* translators: 1: the shop's address, 2: an email address, 3 and 4: links */
					esc( __( 'Connecting sends your shop\'s address (%1$s), its name and your email address (%2$s) to the TropShip service, which this plugin needs to work. Once you\'re selling, each paid order\'s Tropicana Wholesale items go to it with the customer\'s name, delivery address, email and mobile number, so Tropicana Wholesale can deliver them. See the %3$s and %4$s.', 'tropship-for-woocommerce' ) ),
					esc( cfg.siteUrl ), esc( cfg.email ),
					`<a href="${ esc( cfg.termsUrl ) }" target="_blank" rel="noopener">${ esc( __( 'terms', 'tropship-for-woocommerce' ) ) }</a>`,
					`<a href="${ esc( cfg.privacyUrl ) }" target="_blank" rel="noopener">${ esc( __( 'privacy policy', 'tropship-for-woocommerce' ) ) }</a>`
				) }</p>
				<p><button class="button button-primary button-hero" data-action="connect">${ esc( __( 'Connect this shop to TropShip', 'tropship-for-woocommerce' ) ) }</button></p>
			</div>`
		);
	}

	// ---- Set-up
	function setupTab() {
		const s = state.store;
		const live = s.mode === 'live';
		const loginOk = s.tropship_login_ok === true;
		const trial = state.plan.trial_days > 0;
		const showLogin = ! loginOk || changingLogin;
		const phoneOk = s.phone_field && s.phone_field !== 'hidden';
		const shopOk = s.currency === 'GBP' && s.ships_to_uk === true;
		const sync = state.sync;
		const steps = [
			{
				done: s.plan_ok,
				title: trial ? __( 'Start your free trial', 'tropship-for-woocommerce' ) : __( 'Start your plan', 'tropship-for-woocommerce' ),
				body: s.plan_ok
					? ( s.plan_status === 'trialing'
						? sprintf( /* translators: %s: a date */ __( 'Your free trial runs until %s.', 'tropship-for-woocommerce' ), day( s.plan_trial_end ) )
						: __( 'Your plan is active.', 'tropship-for-woocommerce' ) ) + ` <a href="#" data-tab="plan">${ esc( __( 'See your plan', 'tropship-for-woocommerce' ) ) }</a>`
					: planOffer(),
				actions: s.plan_ok ? '' : `<button class="button button-primary" data-tab="plan">${ esc( trial ? __( 'Start free trial', 'tropship-for-woocommerce' ) : __( 'Start plan', 'tropship-for-woocommerce' ) ) }</button>`,
			},
			{
				done: loginOk && ! changingLogin,
				title: __( 'Connect your TropShip account', 'tropship-for-woocommerce' ),
				body: ! showLogin
					? sprintf( /* translators: %s: the last characters of the login */ __( 'Connected (API client ID ending %s).', 'tropship-for-woocommerce' ), esc( s.tropship_client_id_hint || '' ) ) + ` <a href="#" data-action="change-login">${ esc( __( 'Change', 'tropship-for-woocommerce' ) ) }</a>`
					: `${ esc( __( 'Enter the API client ID and secret from your Tropicana Wholesale account (My Account → API Credentials). They\'re kept encrypted by TropShip, never in your shop.', 'tropship-for-woocommerce' ) ) }
						${ s.tropship_login_message ? `<p class="tropship-wc-error">${ esc( s.tropship_login_message ) }</p>` : '' }
						<form id="tropship-wc-login" autocomplete="off">
							<p><label>${ esc( __( 'API client ID', 'tropship-for-woocommerce' ) ) }<br><input type="text" name="client_id" class="regular-text" required maxlength="200"></label></p>
							<p><label>${ esc( __( 'API client secret', 'tropship-for-woocommerce' ) ) }<br><input type="password" name="client_secret" class="regular-text" required maxlength="500" autocomplete="new-password"></label></p>
							<p><button class="button button-primary" type="submit">${ esc( __( 'Connect', 'tropship-for-woocommerce' ) ) }</button></p>
						</form>`,
				actions: '',
			},
			{
				done: s.setup_test_ok === true,
				title: __( 'Run a test order', 'tropship-for-woocommerce' ),
				body: s.setup_test_ok
					? __( "Tropicana Wholesale checked a sample order and it's all fine.", 'tropship-for-woocommerce' )
					: esc( __( 'We send Tropicana Wholesale a sample order to check (nothing is ordered or charged).', 'tropship-for-woocommerce' ) ) + ( s.setup_test_message ? `<p class="tropship-wc-error">${ esc( s.setup_test_message ) }</p>` : '' ),
				actions: s.setup_test_ok ? '' : `<button class="button" data-action="test" ${ loginOk ? '' : 'disabled' }>${ esc( __( 'Run test order', 'tropship-for-woocommerce' ) ) }</button>`,
			},
			{
				done: phoneOk,
				title: __( 'Ask for a phone number at checkout', 'tropship-for-woocommerce' ),
				body: phoneOk
					? __( 'Your checkout asks for a phone number. When a basket has TropShip items, TropShip checks it\'s a UK mobile (DPD texts the customer) and that the delivery is to mainland UK.', 'tropship-for-woocommerce' )
					: __( 'DPD texts the customer delivery updates, so TropShip only sends orders with a UK mobile number, and your checkout hides the phone field. Show it: edit your Checkout page, select the checkout block, and switch the phone field on (or, with the classic checkout, Appearance → Customise → WooCommerce → Checkout).', 'tropship-for-woocommerce' ),
				actions: phoneOk ? '' : `<button class="button" data-action="reload">${ esc( __( 'Check again', 'tropship-for-woocommerce' ) ) }</button>`,
			},
			{
				done: shopOk,
				title: __( 'Sell in pounds and ship to the UK', 'tropship-for-woocommerce' ),
				body: shopOk
					? __( 'Your shop sells in pounds and ships to the UK.', 'tropship-for-woocommerce' )
					: ( s.currency !== 'GBP'
						? sprintf( /* translators: %s: a currency code */ __( 'Your shop sells in %s. TropShip prices are in pounds, so the shop\'s currency needs to be Pound sterling.', 'tropship-for-woocommerce' ), esc( s.currency || '?' ) ) + ` <a href="${ esc( cfg.generalUrl ) }">${ esc( __( 'WooCommerce settings', 'tropship-for-woocommerce' ) ) }</a>`
						: __( 'Your shop doesn\'t ship to the United Kingdom. TropShip delivers to mainland UK addresses, so add the UK to where you ship.', 'tropship-for-woocommerce' ) + ` <a href="${ esc( cfg.shippingUrl ) }">${ esc( __( 'Shipping settings', 'tropship-for-woocommerce' ) ) }</a>` ),
				actions: shopOk ? '' : `<button class="button" data-action="reload">${ esc( __( 'Check again', 'tropship-for-woocommerce' ) ) }</button>`,
			},
			{
				done: sync.selected > 0,
				title: __( 'Choose what to sell', 'tropship-for-woocommerce' ),
				body: sync.selected > 0
					? sprintf( /* translators: 1: products chosen, 2: products in the shop */ __( '%1$d products chosen, %2$d in your shop so far.', 'tropship-for-woocommerce' ), sync.selected, sync.in_shop ) +
						( sync.products > 0 && s.plan_ok ? ' ' + sprintf( /* translators: %d: number of products */ __( '%d more on the way.', 'tropship-for-woocommerce' ), sync.products ) : '' ) +
						( sync.selected > 0 && ! s.plan_ok ? ' ' + __( 'They\'re added to your shop once your plan has started.', 'tropship-for-woocommerce' ) : '' ) +
						( sync.with_errors > 0 ? ` <span class="tropship-wc-error">${ esc( sprintf( /* translators: %d: number of products */ __( "%d couldn't be added yet; TropShip keeps trying.", 'tropship-for-woocommerce' ), sync.with_errors ) ) }</span>` : '' )
					: __( "Pick brands or single products from Tropicana Wholesale's range and set your markup.", 'tropship-for-woocommerce' ),
				actions: `<button class="button" data-tab="products">${ esc( __( 'Choose products', 'tropship-for-woocommerce' ) ) }</button> <button class="button button-link" data-tab="settings">${ esc( __( 'Product pricing', 'tropship-for-woocommerce' ) ) }</button>`,
			},
			{
				done: live,
				title: __( 'Go live', 'tropship-for-woocommerce' ),
				body: live
					? sprintf( /* translators: %s: a date and time */ __( 'Live since %s. Paid orders with TropShip items go to Tropicana Wholesale automatically.', 'tropship-for-woocommerce' ), when( s.went_live_at ) )
					: __( 'Until then your TropShip products stay as drafts, and any order is only checked with Tropicana Wholesale, never placed.', 'tropship-for-woocommerce' ),
				actions: live ? '' : `<button class="button button-primary" data-action="go-live">${ esc( __( 'Go live', 'tropship-for-woocommerce' ) ) }</button>`,
			},
		];
		const liveCard = live
			? `<div class="card tropship-wc-card">
				<h2>${ esc( s.selling_paused ? __( 'Selling is paused', 'tropship-for-woocommerce' ) : __( 'Your TropShip products are on sale', 'tropship-for-woocommerce' ) ) }</h2>
				<p>${ esc( s.selling_paused
					? __( "TropShip products are drafts, and orders that haven't gone to Tropicana Wholesale wait until you resume.", 'tropship-for-woocommerce' )
					: __( "Pausing hides them all at once and holds orders that haven't gone yet (orders already sent aren't affected).", 'tropship-for-woocommerce' ) ) }</p>
				<p><button class="button" data-action="pause">${ esc( s.selling_paused ? __( 'Resume selling', 'tropship-for-woocommerce' ) : __( 'Pause selling', 'tropship-for-woocommerce' ) ) }</button>
				<button class="button" data-action="update">${ esc( __( 'Update my shop now', 'tropship-for-woocommerce' ) ) }</button>
				<button class="button button-link" data-action="resync">${ esc( __( 'Write every product again', 'tropship-for-woocommerce' ) ) }</button></p>
			</div>`
			: '';
		return (
			`<ol class="tropship-wc-steps">${ steps.map( ( st, i ) => `
				<li class="${ st.done ? 'done' : '' }">
					<span class="dot">${ st.done ? '✓' : i + 1 }</span>
					<div><h3>${ esc( st.title ) }</h3><div>${ st.body }</div>${ st.actions ? `<p class="actions">${ st.actions }</p>` : '' }</div>
				</li>` ).join( '' ) }</ol>` +
			liveCard +
			`<p class="description">${ sprintf(
				/* translators: 1: number of products, 2: date and time */
				esc( __( "Tropicana Wholesale's range: %1\$d products. Prices and stock last checked %2\$s (they're checked every hour).", 'tropship-for-woocommerce' ) ),
				state.catalogue.products, esc( when( state.catalogue.last_pull?.finished_at ) )
			) }${ state.site_verified ? '' : ' ' + esc( __( "TropShip can't call your shop directly yet, so updates arrive when your shop next checks (at least hourly).", 'tropship-for-woocommerce' ) ) + ` <a href="#" data-action="verify">${ esc( __( 'Try again', 'tropship-for-woocommerce' ) ) }</a>` }</p>`
		);
	}

	function planOffer() {
		const p = state.plan;
		if ( ! p.ready ) {
			return esc( __( "Plans can't be started just yet. Please try again later.", 'tropship-for-woocommerce' ) );
		}
		return esc( p.trial_days > 0
			? sprintf( /* translators: 1: price, 2: number of days */ __( '%1$s a month, with %2$d days free. Cancel any time.', 'tropship-for-woocommerce' ), money( p.price ), p.trial_days )
			: sprintf( /* translators: %s: price */ __( '%s a month. Cancel any time.', 'tropship-for-woocommerce' ), money( p.price ) ) );
	}

	// ---- Products
	function productsTab() {
		if ( ! brands ) {
			loadBrands();
			return `<p>${ esc( __( 'Loading…', 'tropship-for-woocommerce' ) ) }</p>`;
		}
		const s = state.store;
		const pages = Math.ceil( fam.total / PAGE );
		return (
			`<p>${ esc( __( 'Tick a brand to sell everything in it (new products are added as Tropicana Wholesale lists them), or pick single products below.', 'tropship-for-woocommerce' ) ) }
			${ s.only_with_photos ? esc( __( 'Only products with a photo are added.', 'tropship-for-woocommerce' ) ) + ` <a href="#" data-tab="settings">${ esc( __( 'Change', 'tropship-for-woocommerce' ) ) }</a>` : '' }</p>
			<div class="tropship-wc-brands">${ brands.map( ( b ) => `
				<label><input type="checkbox" data-brand="${ esc( b.brand ) }" ${ b.selected ? 'checked' : '' }> ${ esc( b.brand ) } <span class="count">(${ b.families })</span></label>` ).join( '' ) }</div>
			<form id="tropship-wc-search" class="tropship-wc-filter">
				<select name="brand"><option value="">${ esc( __( 'All brands', 'tropship-for-woocommerce' ) ) }</option>${ brands.map( ( b ) => `<option value="${ esc( b.brand ) }" ${ b.brand === fam.brand ? 'selected' : '' }>${ esc( b.brand ) }</option>` ).join( '' ) }</select>
				<input type="search" name="search" value="${ esc( fam.search ) }" placeholder="${ esc( __( 'Search products', 'tropship-for-woocommerce' ) ) }">
				<button class="button">${ esc( __( 'Search', 'tropship-for-woocommerce' ) ) }</button>
			</form>
			<table class="widefat striped tropship-wc-table"><thead><tr>
				<th></th><th>${ esc( __( 'Product', 'tropship-for-woocommerce' ) ) }</th><th>${ esc( __( 'Options', 'tropship-for-woocommerce' ) ) }</th><th>${ esc( __( 'Your price from', 'tropship-for-woocommerce' ) ) }</th><th>${ esc( __( 'In your shop', 'tropship-for-woocommerce' ) ) }</th><th></th>
			</tr></thead><tbody>${ fam.items.length ? fam.items.map( ( f ) => `<tr>
				<td class="thumb">${ f.image_url ? `<img src="${ esc( f.image_url ) }" alt="" loading="lazy">` : '' }</td>
				<td><strong>${ esc( f.name ) }</strong><br><span class="description">${ esc( f.brand || '' ) }${ f.category ? ' · ' + esc( f.category ) : '' }</span></td>
				<td>${ f.variants }${ f.in_stock < f.variants ? ` <span class="description">(${ esc( sprintf( /* translators: %d: number in stock */ __( '%d in stock', 'tropship-for-woocommerce' ), f.in_stock ) ) })</span>` : '' }</td>
				<td>${ money( f.price_from ) }<br><span class="description">${ esc( sprintf( /* translators: %s: trade price */ __( 'trade %s ex VAT', 'tropship-for-woocommerce' ), money( f.trade_from ) ) ) }</span></td>
				<td>${ f.sync_state === 'active' ? '✓' : f.sync_state === 'error' ? esc( __( 'Trying again', 'tropship-for-woocommerce' ) ) : f.selected ? esc( __( 'On its way', 'tropship-for-woocommerce' ) ) : '' }</td>
				<td><button class="button ${ f.selected ? '' : 'button-primary' }" data-family="${ esc( f.id ) }" data-selected="${ f.selected ? 1 : 0 }" data-brand-selected="${ f.brand_selected ? 1 : 0 }">${ esc( f.selected ? __( "Don't sell", 'tropship-for-woocommerce' ) : __( 'Sell', 'tropship-for-woocommerce' ) ) }</button></td>
			</tr>` ).join( '' ) : `<tr><td colspan="6">${ esc( __( 'No products found.', 'tropship-for-woocommerce' ) ) }</td></tr>` }</tbody></table>
			${ pages > 1 ? `<p class="tropship-wc-pages">
				<button class="button" data-action="fam-prev" ${ fam.offset <= 0 ? 'disabled' : '' }>‹</button>
				${ esc( sprintf( /* translators: 1: page, 2: pages */ __( 'Page %1$d of %2$d', 'tropship-for-woocommerce' ), Math.floor( fam.offset / PAGE ) + 1, pages ) ) }
				<button class="button" data-action="fam-next" ${ fam.offset + PAGE >= fam.total ? 'disabled' : '' }>›</button></p>` : '' }`
		);
	}

	async function loadBrands() {
		try {
			brands = ( await call( 'brands' ) ).brands;
			await loadFamilies( false );
		} catch ( e ) {
			brands = [];
			say( e.message, true );
		}
		render();
	}

	async function loadFamilies( draw = true ) {
		const r = await call( 'families', { brand: fam.brand, search: fam.search, offset: fam.offset, limit: PAGE } );
		fam.total = r.total;
		fam.items = r.items;
		if ( draw ) {
			render();
		}
	}

	async function select( payload ) {
		const r = await call( 'selection', payload );
		state = r.state;
		brands = ( await call( 'brands' ) ).brands;
		await loadFamilies( false );
		render();
		await updateShop();
		await loadFamilies();
	}

	// ---- Pricing & settings
	function settingsTab() {
		const s = state.store;
		const check = ( name, on, label, help ) => `<p><label><input type="checkbox" name="${ name }" ${ on ? 'checked' : '' }> ${ esc( label ) }</label>${ help ? `<br><span class="description">${ esc( help ) }</span>` : '' }</p>`;
		return `<form id="tropship-wc-settings" class="tropship-wc-settings">
			<h2>${ esc( __( 'Product pricing', 'tropship-for-woocommerce' ) ) }</h2>
			<p><label>${ esc( __( 'Markup on Tropicana Wholesale\'s trade price', 'tropship-for-woocommerce' ) ) }<br><input type="number" name="markup_percent" min="0" max="500" step="0.01" value="${ esc( s.markup_percent ) }" class="small-text"> %</label><br>
			<span class="description">${ esc( s.prices_include_tax
				? __( 'Your price = trade price + VAT + your markup. (Your shop\'s prices include VAT.)', 'tropship-for-woocommerce' )
				: __( 'Your price = trade price + your markup, and WooCommerce adds VAT at checkout. (Your shop\'s prices are entered without VAT.)', 'tropship-for-woocommerce' ) ) }
			${ esc( __( 'Tropicana Wholesale also charges you £5 + VAT per order for delivery: allow for it in your own delivery charge.', 'tropship-for-woocommerce' ) ) }</span></p>
			<p><label>${ esc( __( 'Round prices', 'tropship-for-woocommerce' ) ) }<br><select name="rounding">
				<option value="x.99" ${ s.rounding === 'x.99' ? 'selected' : '' }>${ esc( __( 'Up to the next .99 (£12.99)', 'tropship-for-woocommerce' ) ) }</option>
				<option value="whole" ${ s.rounding === 'whole' ? 'selected' : '' }>${ esc( __( 'Up to the next pound (£13.00)', 'tropship-for-woocommerce' ) ) }</option>
				<option value="none" ${ s.rounding === 'none' ? 'selected' : '' }>${ esc( __( "Don't round (£12.47)", 'tropship-for-woocommerce' ) ) }</option></select></label></p>
			<h2>${ esc( __( 'Products', 'tropship-for-woocommerce' ) ) }</h2>
			${ check( 'only_with_photos', s.only_with_photos, __( 'Only add products that have a photo', 'tropship-for-woocommerce' ), '' ) }
			<p><label>${ esc( __( 'Once you\'re live, add products as', 'tropship-for-woocommerce' ) ) }<br><select name="product_status">
				<option value="publish" ${ s.product_status === 'publish' ? 'selected' : '' }>${ esc( __( 'On sale straight away', 'tropship-for-woocommerce' ) ) }</option>
				<option value="draft" ${ s.product_status === 'draft' ? 'selected' : '' }>${ esc( __( 'Drafts, for me to publish', 'tropship-for-woocommerce' ) ) }</option></select></label></p>
			<h2>${ esc( __( 'Orders', 'tropship-for-woocommerce' ) ) }</h2>
			${ check( 'auto_send', s.auto_send, __( 'Send TropShip items to Tropicana Wholesale as soon as an order is paid', 'tropship-for-woocommerce' ), __( 'Off: each order waits for you to choose "TropShip: send to TropShip" in its order actions.', 'tropship-for-woocommerce' ) ) }
			${ check( 'auto_complete', s.auto_complete, __( 'Mark the order completed once Tropicana Wholesale has accepted it', 'tropship-for-woocommerce' ), __( 'Only when everything on the order is a TropShip item. WooCommerce then sends the customer its "order complete" email.', 'tropship-for-woocommerce' ) ) }
			<h2>${ esc( __( 'Messages from TropShip', 'tropship-for-woocommerce' ) ) }</h2>
			<p><label>${ esc( __( 'Email for messages about orders that need you, and your plan', 'tropship-for-woocommerce' ) ) }<br><input type="email" name="owner_email" class="regular-text" value="${ esc( s.owner_email || '' ) }" required></label></p>
			<p><button class="button button-primary" type="submit">${ esc( __( 'Save', 'tropship-for-woocommerce' ) ) }</button></p>
		</form>`;
	}

	// ---- Orders
	const STATUS = {
		sent: __( 'Sent to Tropicana Wholesale', 'tropship-for-woocommerce' ), rejected: __( 'Not sent', 'tropship-for-woocommerce' ), needs_check: __( 'Please check', 'tropship-for-woocommerce' ), cancelled: __( "Won't be sent", 'tropship-for-woocommerce' ),
		received: __( 'Waiting to go', 'tropship-for-woocommerce' ), sending: __( 'Sending…', 'tropship-for-woocommerce' ),
	};
	function ordersTab() {
		if ( orders.items === null ) {
			loadOrders();
			return `<p>${ esc( __( 'Loading…', 'tropship-for-woocommerce' ) ) }</p>`;
		}
		if ( ! orders.items.length ) {
			return `<p>${ esc( __( "No orders with TropShip items yet. When one is paid, its TropShip items go to Tropicana Wholesale and it's listed here.", 'tropship-for-woocommerce' ) ) }</p>`;
		}
		return `<table class="widefat striped tropship-wc-table"><thead><tr>
			<th>${ esc( __( 'Order', 'tropship-for-woocommerce' ) ) }</th><th>${ esc( __( 'TropShip', 'tropship-for-woocommerce' ) ) }</th><th>${ esc( __( 'Items', 'tropship-for-woocommerce' ) ) }</th><th>${ esc( __( 'Details', 'tropship-for-woocommerce' ) ) }</th><th>${ esc( __( 'Updated', 'tropship-for-woocommerce' ) ) }</th><th></th>
		</tr></thead><tbody>${ orders.items.map( ( o ) => {
			const waitingOnOwner = o.status === 'received' && o.hold_reason;
			const label = o.status === 'sent' && o.mode === 'test' ? __( 'Checked by Tropicana Wholesale (test)', 'tropship-for-woocommerce' ) : STATUS[ o.status ] || o.status;
			return `<tr class="${ [ 'rejected', 'needs_check' ].includes( o.status ) || waitingOnOwner ? 'attention' : '' }">
				<td><a href="${ esc( cfg.orderUrl + o.wc_order_id ) }">#${ esc( o.number || o.wc_order_id ) }</a></td>
				<td><strong>${ esc( label ) }</strong></td>
				<td>${ ( o.items || [] ).map( ( i ) => `${ i.quantity } × ${ esc( i.name || i.product_code ) }` ).join( '<br>' ) }</td>
				<td>${ o.request_id ? esc( sprintf( /* translators: %s: request number */ __( 'TropShip request %s', 'tropship-for-woocommerce' ), o.request_id ) ) + '<br>' : '' }${ o.status === 'sent' && o.mode !== 'test' ? '' : esc( o.hold_reason || o.message || '' ) }<br><span class="description">${ esc( o.reference ) }</span></td>
				<td>${ esc( when( o.updated_at ) ) }</td>
				<td>${ o.status === 'needs_check'
					? `<button class="button" data-order="${ o.wc_order_id }" data-do="placed">${ esc( __( 'It was placed', 'tropship-for-woocommerce' ) ) }</button> <button class="button" data-order="${ o.wc_order_id }" data-do="again">${ esc( __( "It wasn't: send again", 'tropship-for-woocommerce' ) ) }</button>`
					: waitingOnOwner ? `<button class="button" data-order="${ o.wc_order_id }" data-do="again">${ esc( __( 'Send now', 'tropship-for-woocommerce' ) ) }</button>` : '' }</td>
			</tr>`;
		} ).join( '' ) }</tbody></table>
		${ orders.total > PAGE ? `<p class="tropship-wc-pages">
			<button class="button" data-action="ord-prev" ${ orders.offset <= 0 ? 'disabled' : '' }>‹</button>
			<button class="button" data-action="ord-next" ${ orders.offset + PAGE >= orders.total ? 'disabled' : '' }>›</button></p>` : '' }
		<p class="description">${ esc( __( 'An order that wasn\'t sent can be put right in the order itself (a missing mobile number, say) and sent with "TropShip: send to TropShip" in its order actions.', 'tropship-for-woocommerce' ) ) }</p>`;
	}

	async function loadOrders() {
		try {
			const r = await call( 'orders', { offset: orders.offset, limit: PAGE } );
			orders.total = r.total;
			orders.items = r.items;
		} catch ( e ) {
			orders.items = [];
			say( e.message, true );
		}
		render();
	}

	// ---- Plan
	function planTab() {
		const s = state.store;
		const p = state.plan;
		const status = s.plan_status;
		let text;
		let actions = '';
		const billing = `<button class="button" data-action="portal">${ esc( __( 'Billing and invoices', 'tropship-for-woocommerce' ) ) }</button>`;
		if ( s.plan_ok && status === 'trialing' ) {
			text = s.plan_cancel_at_period_end
				? sprintf( /* translators: %s: a date */ __( "You're on the free trial until %s. It's set to end then, and nothing will be charged.", 'tropship-for-woocommerce' ), day( s.plan_trial_end ) )
				: sprintf( /* translators: 1: a date, 2: price */ __( "You're on the free trial until %1$s. After that it's %2$s a month.", 'tropship-for-woocommerce' ), day( s.plan_trial_end ), money( p.price ) );
			actions = billing;
		} else if ( s.plan_ok && status === 'active' ) {
			text = s.plan_cancel_at_period_end
				? sprintf( /* translators: %s: a date */ __( 'Your plan is set to end on %s. Open "Billing and invoices" to keep it going.', 'tropship-for-woocommerce' ), day( s.plan_period_end ) )
				: sprintf( /* translators: 1: price, 2: a date */ __( 'Your plan is active: %1$s a month. Next payment on %2$s.', 'tropship-for-woocommerce' ), money( p.price ), day( s.plan_period_end ) );
			actions = billing;
		} else if ( status === 'past_due' || status === 'unpaid' || status === 'paused' || status === 'incomplete' ) {
			text = __( "Your plan's last payment didn't go through. Open \"Billing and invoices\" to update your card.", 'tropship-for-woocommerce' );
			actions = billing;
		} else {
			text = planOffer() + ' ' + esc( __( "You pay on Stripe's secure page; TropShip never sees your card.", 'tropship-for-woocommerce' ) );
			actions = p.ready ? `<button class="button button-primary button-hero" data-action="start-plan">${ esc( p.trial_days > 0 ? __( 'Start free trial', 'tropship-for-woocommerce' ) : __( 'Start plan', 'tropship-for-woocommerce' ) ) }</button>` : '';
			if ( s.stripe_customer_id ) {
				actions += ' ' + billing;
			}
		}
		return `<div class="card tropship-wc-card">
			<h2>${ esc( __( 'TropShip for WooCommerce', 'tropship-for-woocommerce' ) ) }</h2>
			<p>${ s.plan_ok || status ? esc( text ) : text }</p>
			<p>${ actions } <button class="button button-link" data-action="refresh-plan">${ esc( __( 'Check again', 'tropship-for-woocommerce' ) ) }</button></p>
			<p class="description">${ esc( __( 'Cancel any time from "Billing and invoices": the plan runs to the end of the period you\'ve paid for. Deleting the plugin from your shop ends the plan the same way. Tropicana Wholesale\'s own charges (products and £5 + VAT delivery per order) are billed to your TropShip account by Tropicana Wholesale.', 'tropship-for-woocommerce' ) ) }</p>
		</div>`;
	}

	// ------------------------------------------------------------------------------------------
	// Buttons
	// ------------------------------------------------------------------------------------------
	function wire() {
		app.querySelectorAll( '[data-tab]' ).forEach( ( el ) => el.addEventListener( 'click', ( e ) => {
			e.preventDefault();
			tab = el.dataset.tab;
			notice = null;
			if ( tab === 'orders' ) {
				orders.items = null;
			}
			render();
		} ) );
		const on = ( action, fn ) => app.querySelectorAll( `[data-action="${ action }"]` ).forEach( ( el ) => el.addEventListener( 'click', ( e ) => {
			e.preventDefault();
			busy( el.tagName === 'BUTTON' ? el : null, () => fn( el ) );
		} ) );
		on( 'dismiss', async () => say( null ) );
		on( 'connect', async () => {
			state = await ajax( 'tropship_wc_connect' );
			connected = true;
			say( __( 'Connected. A few steps and your shop is ready.', 'tropship-for-woocommerce' ) );
		} );
		on( 'reload', async () => {
			await loadState();
			render();
		} );
		on( 'verify', async () => {
			await call( 'verify-site' );
			await loadState();
			render();
		} );
		on( 'change-login', async () => {
			changingLogin = true;
			render();
		} );
		on( 'test', async () => {
			const r = await call( 'setup-test' );
			state = r.state;
			say( r.test.ok ? __( 'Test order passed.', 'tropship-for-woocommerce' ) : r.test.message || __( "The test order didn't pass.", 'tropship-for-woocommerce' ), ! r.test.ok );
		} );
		on( 'go-live', async () => {
			const r = await call( 'go-live' );
			state = r.state;
			if ( ! r.result.live ) {
				return say( __( 'Before going live:', 'tropship-for-woocommerce' ) + ' ' + ( r.result.missing || [] ).join( '; ' ) + '.', true );
			}
			say( __( "You're live. Your TropShip products are going on sale.", 'tropship-for-woocommerce' ) );
			await updateShop();
		} );
		on( 'pause', async () => {
			const r = await call( 'pause', { paused: ! state.store.selling_paused } );
			state = r.state;
			render();
			await updateShop();
		} );
		on( 'update', async () => updateShop() );
		on( 'resync', async () => {
			if ( ! window.confirm( __( 'Write every TropShip product in your shop again from Tropicana Wholesale\'s details? This can take a few minutes.', 'tropship-for-woocommerce' ) ) ) {
				return;
			}
			state = ( await call( 'resync' ) ).state;
			await updateShop();
		} );
		on( 'start-plan', async () => {
			window.location.href = ( await call( 'plan/start' ) ).url;
		} );
		on( 'portal', async () => {
			window.location.href = ( await call( 'plan/portal' ) ).url;
		} );
		on( 'refresh-plan', async () => {
			state = ( await call( 'plan/refresh' ) ).state;
			render();
		} );
		on( 'fam-prev', async () => {
			fam.offset = Math.max( 0, fam.offset - PAGE );
			await loadFamilies();
		} );
		on( 'fam-next', async () => {
			fam.offset += PAGE;
			await loadFamilies();
		} );
		on( 'ord-prev', async () => {
			orders.offset = Math.max( 0, orders.offset - PAGE );
			await loadOrders();
		} );
		on( 'ord-next', async () => {
			orders.offset += PAGE;
			await loadOrders();
		} );

		const login = document.getElementById( 'tropship-wc-login' );
		if ( login ) {
			login.addEventListener( 'submit', ( e ) => {
				e.preventDefault();
				const fd = new FormData( login );
				busy( login.querySelector( 'button' ), async () => {
					const r = await call( 'tropship', { client_id: fd.get( 'client_id' ), client_secret: fd.get( 'client_secret' ) } );
					state = r.state;
					changingLogin = ! r.login.ok;
					say( r.login.ok ? __( 'TropShip account connected.', 'tropship-for-woocommerce' ) : r.login.message, ! r.login.ok );
				} );
			} );
		}
		const settings = document.getElementById( 'tropship-wc-settings' );
		if ( settings ) {
			settings.addEventListener( 'submit', ( e ) => {
				e.preventDefault();
				const fd = new FormData( settings );
				busy( settings.querySelector( 'button[type="submit"]' ), async () => {
					const r = await call( 'settings', { settings: {
						markup_percent: Number( fd.get( 'markup_percent' ) ), rounding: fd.get( 'rounding' ), only_with_photos: fd.has( 'only_with_photos' ),
						product_status: fd.get( 'product_status' ), auto_send: fd.has( 'auto_send' ), auto_complete: fd.has( 'auto_complete' ), owner_email: fd.get( 'owner_email' ),
					} } );
					state = r.state;
					brands = null;
					say( __( 'Saved.', 'tropship-for-woocommerce' ) );
					await updateShop();
				} );
			} );
		}
		const search = document.getElementById( 'tropship-wc-search' );
		if ( search ) {
			search.addEventListener( 'submit', ( e ) => {
				e.preventDefault();
				const fd = new FormData( search );
				fam.brand = String( fd.get( 'brand' ) || '' );
				fam.search = String( fd.get( 'search' ) || '' );
				fam.offset = 0;
				busy( search.querySelector( 'button' ), () => loadFamilies() );
			} );
			search.querySelector( 'select' ).addEventListener( 'change', () => search.requestSubmit() );
		}
		app.querySelectorAll( '[data-brand]' ).forEach( ( el ) => el.addEventListener( 'change', () => {
			el.disabled = true;
			select( el.checked ? { add_brands: [ el.dataset.brand ] } : { remove_brands: [ el.dataset.brand ] } ).catch( ( e ) => say( e.message, true ) );
		} ) );
		app.querySelectorAll( '[data-family]' ).forEach( ( el ) => el.addEventListener( 'click', () => busy( el, async () => {
			const id = el.dataset.family;
			const selected = el.dataset.selected === '1';
			const inBrand = el.dataset.brandSelected === '1';
			// In a ticked brand, "don't sell" takes it out and "sell" puts it back; outside one, "sell" adds just this product.
			await select( selected ? ( inBrand ? { exclude: [ id ] } : { clear: [ id ] } ) : ( inBrand ? { clear: [ id ] } : { include: [ id ] } ) );
		} ) ) );
		app.querySelectorAll( '[data-order]' ).forEach( ( el ) => el.addEventListener( 'click', () => busy( el, async () => {
			const id = Number( el.dataset.order );
			if ( el.dataset.do === 'placed' ) {
				const request = window.prompt( __( "Tropicana Wholesale's TropShip request number, if you have it (optional):", 'tropship-for-woocommerce' ), '' );
				if ( request === null ) {
					return;
				}
				await call( 'orders/confirm-placed', { wc_order_id: id, request_id: request } );
			} else {
				await call( 'orders/send-again', { wc_order_id: id } );
			}
			await ajax( 'tropship_wc_fetch' );
			await loadState();
			await loadOrders();
		} ) ) );
	}

	// ------------------------------------------------------------------------------------------
	// Start
	// ------------------------------------------------------------------------------------------
	( async function start() {
		if ( ! connected ) {
			return render();
		}
		try {
			if ( cfg.planDone ) {
				// back from Stripe's page: ask how the plan is now, rather than wait to be told
				state = ( await call( 'plan/refresh' ) ).state;
				tab = 'setup';
				window.history.replaceState( {}, '', cfg.pageUrl );
				if ( state.store.plan_ok ) {
					notice = { text: __( 'Your plan has started.', 'tropship-for-woocommerce' ), bad: false };
				}
			} else {
				await loadState();
			}
			render();
			if ( state.sync.products > 0 && state.store.plan_ok ) {
				updateShop();
			}
		} catch ( e ) {
			if ( ! connected ) {
				notice = { text: __( 'This shop needs connecting to TropShip again.', 'tropship-for-woocommerce' ), bad: true };
				return render();
			}
			app.innerHTML = `<div class="notice notice-error inline"><p>${ esc( e.message ) }</p></div><p><button class="button" id="tropship-wc-retry">${ esc( __( 'Try again', 'tropship-for-woocommerce' ) ) }</button></p>`;
			document.getElementById( 'tropship-wc-retry' ).addEventListener( 'click', () => window.location.reload() );
		}
	} )();
} )();
