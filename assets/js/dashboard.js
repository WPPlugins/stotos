/**
 * Stotos Customer Loyalty dashboard (vanilla JS, no dependencies).
 * All user data is inserted via textContent — never innerHTML.
 */
( function () {
	'use strict';

	var cfg = window.STWPDash || {};
	var i18n = cfg.i18n || {};
	// Which screen we are on; components render only when their markup exists.
	var wrap = document.querySelector( '[data-stwp-view]' );
	var view = wrap ? wrap.getAttribute( 'data-stwp-view' ) : '';
	var compact = 'dashboard' === view;

	var PERIODS = [ '1d', '7d', '30d', '90d', '1y', 'this_month', 'last_month', 'this_year' ];
	var PER_PAGE_OPTIONS = [ 10, 25, 50, 100 ];
	var SORT_KEYS = [ 'name', 'health_score', 'last_order_date', 'orders_count', 'ltv' ];

	// Period, sort, page size, page and status filter live in the URL so a
	// refresh (or a shared link) lands on the same view.
	var urlState = readUrlState();

	var state = {
		period: urlState.period || cfg.period || '30d',
		data: null,
		loading: false,
		statusFilter: urlState.status || null, // 'healthy' | 'at_risk' | 'churned' | 'prospect' | null
		search: '',
		page: urlState.page || 1,
		perPage: compact ? ( Number( cfg.compactRows ) || 5 ) : ( urlState.perPage || 50 ),
		sortKey: 'sort' in urlState ? urlState.sort : 'ltv', // null = store order, no sorting
		sortDir: urlState.dir || 'desc',
	};

	var STATUSES = [ 'healthy', 'at_risk', 'churned', 'prospect' ];
	var STATUS_COLORS = {
		healthy: 'var(--stwp-success)',
		at_risk: 'var(--stwp-warning)',
		churned: 'var(--stwp-error)',
		prospect: 'var(--stwp-neutral)'
	};

	function $( id ) {
		return document.getElementById( id );
	}

	function readUrlState() {
		var out = {};
		if ( ! window.URLSearchParams ) {
			return out;
		}
		var p = new URLSearchParams( window.location.search );
		if ( PERIODS.indexOf( p.get( 'period' ) ) !== -1 ) {
			out.period = p.get( 'period' );
		}
		if ( SORT_KEYS.indexOf( p.get( 'sort' ) ) !== -1 ) {
			out.sort = p.get( 'sort' );
		} else if ( 'none' === p.get( 'sort' ) ) {
			out.sort = null;
		}
		if ( 'asc' === p.get( 'dir' ) || 'desc' === p.get( 'dir' ) ) {
			out.dir = p.get( 'dir' );
		}
		var per = parseInt( p.get( 'per_page' ), 10 );
		if ( PER_PAGE_OPTIONS.indexOf( per ) !== -1 ) {
			out.perPage = per;
		}
		var page = parseInt( p.get( 'pg' ), 10 );
		if ( page > 1 ) {
			out.page = page;
		}
		if ( [ 'healthy', 'at_risk', 'churned', 'prospect' ].indexOf( p.get( 'status' ) ) !== -1 ) {
			out.status = p.get( 'status' );
		}
		return out;
	}

	// Mirror the view state into the query string without reloading; defaults are dropped.
	function syncUrl() {
		if ( ! window.URLSearchParams || ! window.history || ! window.history.replaceState ) {
			return;
		}
		var p = new URLSearchParams( window.location.search );
		var set = function ( key, value, dflt ) {
			if ( value === dflt || value === null || value === undefined || '' === value ) {
				p.delete( key );
			} else {
				p.set( key, String( value ) );
			}
		};
		set( 'period', state.period, '30d' );
		if ( ! compact ) {
			set( 'sort', state.sortKey || 'none', 'ltv' );
			set( 'dir', state.sortKey ? state.sortDir : null, 'desc' );
			set( 'per_page', state.perPage, 50 );
			set( 'pg', state.page, 1 );
			set( 'status', state.statusFilter, null );
		}
		var qs = p.toString();
		window.history.replaceState( null, '', window.location.pathname + ( qs ? '?' + qs : '' ) + window.location.hash );
	}

	function el( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( text !== undefined && text !== null ) {
			node.textContent = String( text );
		}
		return node;
	}

	function statusKey( status ) {
		return String( status || '' ).replace( '-', '_' );
	}

	function tpl( str, a, b ) {
		return String( str || '' ).replace( /%1\$s/g, a ).replace( /%2\$s/g, b );
	}

	// Threshold-aware definition for a status key, or '' when unknown.
	function statusTip( key ) {
		var t = ( state.data && state.data.thresholds ) || {};
		var at = t.at_risk !== undefined ? t.at_risk : '?';
		var ch = t.churned !== undefined ? t.churned : '?';
		var map = { healthy: i18n.tipHealthy, at_risk: i18n.tipAtRisk, churned: i18n.tipChurned, prospect: i18n.tipProspect };
		return map[ key ] ? tpl( map[ key ], at, ch ) : '';
	}

	// Popconfirm: a small bubble anchored to a button, asking before an action.
	var popEl = null;

	function closePop() {
		if ( popEl && popEl.parentNode ) {
			popEl.parentNode.removeChild( popEl );
		}
		popEl = null;
	}

	function popconfirm( anchor, opts ) {
		closePop();
		var pop = el( 'div', 'stwp-pop' );
		pop.setAttribute( 'role', 'dialog' );
		var head = el( 'div', 'stwp-pop-head' );
		head.appendChild( el( 'span', 'stwp-pop-icon', '!' ) );
		head.appendChild( el( 'strong', null, opts.title ) );
		pop.appendChild( head );
		if ( opts.text ) {
			pop.appendChild( el( 'p', 'stwp-pop-text', opts.text ) );
		}
		var row = el( 'div', 'stwp-pop-actions' );
		var no = el( 'button', 'stwp-btn stwp-btn-secondary stwp-btn-sm', opts.cancel || i18n.confirmNo || 'No' );
		no.type = 'button';
		no.addEventListener( 'click', closePop );
		var yes = el( 'button', 'stwp-btn stwp-btn-primary stwp-btn-sm', opts.confirm || i18n.confirmYes || 'Yes' );
		yes.type = 'button';
		yes.addEventListener( 'click', function () {
			closePop();
			opts.onConfirm();
		} );
		row.appendChild( no );
		row.appendChild( yes );
		pop.appendChild( row );
		document.body.appendChild( pop );
		popEl = pop;

		// Above the anchor, flipped below when there is no room; clamped to the viewport.
		var r = anchor.getBoundingClientRect();
		var w = pop.offsetWidth;
		var h = pop.offsetHeight;
		var pad = 8;
		var vw = document.documentElement.clientWidth;
		var below = r.top - h - 10 < pad;
		var left = Math.max( pad, Math.min( Math.round( r.left + r.width / 2 - w / 2 ), vw - w - pad ) );
		pop.style.left = left + 'px';
		pop.style.top = ( below ? Math.round( r.bottom + 10 ) : Math.round( r.top - h - 10 ) ) + 'px';
		pop.style.setProperty( '--stwp-tip-arrow', Math.round( r.left + r.width / 2 - left ) + 'px' );
		pop.classList.toggle( 'is-below', below );
		yes.focus();
	}

	document.addEventListener( 'click', function ( e ) {
		if ( popEl && ! popEl.contains( e.target ) ) {
			closePop();
		}
	} );
	document.addEventListener( 'keydown', function ( e ) {
		if ( 'Escape' === e.key ) {
			closePop();
		}
	} );
	document.addEventListener( 'scroll', closePop, true );

	// Small "?" badge that carries a tooltip; keyboard-focusable.
	function helpIcon( text ) {
		var icon = el( 'span', 'stwp-help', '?' );
		icon.setAttribute( 'data-stwp-tip', text );
		icon.setAttribute( 'tabindex', '0' );
		icon.setAttribute( 'role', 'img' );
		icon.setAttribute( 'aria-label', text );
		return icon;
	}

	var tipBox = null;
	var tipFor = null;

	function tipNode() {
		if ( ! tipBox ) {
			tipBox = el( 'div', 'stwp-tip' );
			tipBox.setAttribute( 'role', 'tooltip' );
			document.body.appendChild( tipBox );
		}
		return tipBox;
	}

	function showTip( target ) {
		var text = target.getAttribute( 'data-stwp-tip' );
		if ( ! text ) {
			return;
		}
		var box = tipNode();
		tipFor = target;
		box.textContent = text;
		box.className = 'stwp-tip';
		box.style.left = '0px';
		box.style.top = '0px';

		var r = target.getBoundingClientRect();
		var w = box.offsetWidth;
		var h = box.offsetHeight;
		var gap = 9;
		var pad = 8;
		var vw = document.documentElement.clientWidth;
		var below = r.top - h - gap < pad;
		var left = Math.round( r.left + r.width / 2 - w / 2 );
		left = Math.max( pad, Math.min( left, vw - w - pad ) );
		var top = below ? Math.round( r.bottom + gap ) : Math.round( r.top - h - gap );

		box.style.left = left + 'px';
		box.style.top = top + 'px';
		box.style.setProperty( '--stwp-tip-arrow', Math.round( r.left + r.width / 2 - left ) + 'px' );
		box.className = 'stwp-tip is-visible' + ( below ? ' is-below' : '' );
	}

	function hideTip() {
		tipFor = null;
		if ( tipBox ) {
			tipBox.className = 'stwp-tip';
		}
	}

	function tipTarget( node ) {
		return node && node.closest ? node.closest( '[data-stwp-tip]' ) : null;
	}

	document.addEventListener( 'mouseover', function ( e ) {
		var t = tipTarget( e.target );
		if ( t && t !== tipFor ) {
			showTip( t );
		}
	} );
	document.addEventListener( 'mouseout', function ( e ) {
		if ( tipFor && ! tipFor.contains( e.relatedTarget ) ) {
			hideTip();
		}
	} );
	document.addEventListener( 'focusin', function ( e ) {
		var t = tipTarget( e.target );
		if ( t ) {
			showTip( t );
		}
	} );
	document.addEventListener( 'focusout', hideTip );
	document.addEventListener( 'scroll', hideTip, true );
	document.addEventListener( 'keydown', function ( e ) {
		if ( 'Escape' === e.key ) {
			hideTip();
		}
	} );
	// Touch: tapping the "?" toggles the tip and must not trigger the parent
	// (a sortable column header or a clickable row).
	document.addEventListener( 'click', function ( e ) {
		var t = tipTarget( e.target );
		if ( t && t.classList.contains( 'stwp-help' ) ) {
			e.preventDefault();
			e.stopPropagation();
			if ( tipFor === t && tipBox && tipBox.classList.contains( 'is-visible' ) ) {
				hideTip();
			} else {
				showTip( t );
			}
		}
	}, true );

	// Money exactly as WooCommerce prints it: the store's symbol, position and
	// separators (cfg.money), so the dashboard matches the Orders screen.
	// Amounts from 1,000 drop the decimals to keep the KPI tiles compact.
	function fmtMoney( value ) {
		var n = Number( value ) || 0;
		var m = cfg.money || {};
		var decimals = n >= 1000 ? 0 : ( typeof m.decimals === 'number' ? m.decimals : 2 );
		var fixed = Math.abs( n ).toFixed( decimals );
		var parts = fixed.split( '.' );
		var whole = parts[ 0 ].replace( /\B(?=(\d{3})+(?!\d))/g, m.thousand !== undefined ? m.thousand : ',' );
		var num = ( n < 0 ? '-' : '' ) + whole + ( parts[ 1 ] ? ( m.decimal || '.' ) + parts[ 1 ] : '' );
		var sym = m.symbol || cfg.currencySymbol || '';
		switch ( m.position || 'left' ) {
			case 'right':
				return num + sym;
			case 'left_space':
				return sym + '\u00a0' + num;
			case 'right_space':
				return num + '\u00a0' + sym;
			default:
				return sym + num;
		}
	}

	function fmtNum( value ) {
		return new Intl.NumberFormat().format( Number( value ) || 0 );
	}

	function fmtDate( iso ) {
		if ( ! iso ) {
			return i18n.never || '—';
		}
		var d = new Date( iso );
		if ( isNaN( d.getTime() ) ) {
			return i18n.never || '—';
		}
		var dd = String( d.getDate() ).padStart( 2, '0' );
		var mm = String( d.getMonth() + 1 ).padStart( 2, '0' );
		return dd + '.' + mm + '.' + d.getFullYear();
	}

	function scoreColor( score ) {
		if ( score >= 75 ) {
			return 'var(--stwp-success)';
		}
		if ( score >= 50 ) {
			return 'var(--stwp-info)';
		}
		if ( score >= 25 ) {
			return 'var(--stwp-warning)';
		}
		return 'var(--stwp-error)';
	}

	// ─── Data loading ─────────────────────────────────────────────────────────

	function fetchData( force ) {
		if ( state.loading ) {
			return;
		}
		state.loading = true;
		// First load: skeletons shaped like the real content. Later loads (period
		// switch, Refresh): keep what is on screen, dim it, spin the Refresh icon.
		if ( ! state.data ) {
			renderSkeleton();
		}
		setLoading( true );

		var url = cfg.restUrl + '?period=' + encodeURIComponent( state.period ) + ( force ? '&force=1' : '' );
		window
			.fetch( url, { headers: { 'X-WP-Nonce': cfg.nonce } } )
			.then( function ( res ) {
				if ( ! res.ok ) {
					throw new Error( 'HTTP ' + res.status );
				}
				return res.json();
			} )
			.then( function ( json ) {
				state.data = json;
				state.loading = false;
				state.page = 1;
				setLoading( false );
				renderAll();
				if ( force ) {
					notice( i18n.refreshed || 'Refreshed', 'success' );
				}
			} )
			.catch( function () {
				state.loading = false;
				setLoading( false );
				notice( i18n.loadError || 'Could not load data.', 'error' );
			} );
	}

	function setLoading( on ) {
		if ( wrap ) {
			wrap.classList.toggle( 'is-loading', on );
			wrap.classList.toggle( 'is-refreshing', on && !! state.data );
			wrap.setAttribute( 'aria-busy', on ? 'true' : 'false' );
		}
		var refresh = $( 'stwp-refresh' );
		if ( refresh ) {
			refresh.disabled = on;
			refresh.classList.toggle( 'is-busy', on );
		}
		document.querySelectorAll( '.stwp-range-btn' ).forEach( function ( b ) {
			b.disabled = on;
		} );
	}

	// Floating messages (top centre, like Stotos), so nothing on the page moves.
	// Errors stay longer; any toast closes on click.
	function notice( message, type ) {
		type = type || 'info';
		var host = $( 'stwp-toasts' );
		if ( ! host ) {
			host = el( 'div' );
			host.id = 'stwp-toasts';
			host.setAttribute( 'aria-live', 'polite' );
			document.body.appendChild( host );
		}
		var toast = el( 'div', 'stwp-toast stwp-toast-' + type );
		var icon = el( 'span', 'stwp-toast-icon', { success: '✓', error: '✕', warning: '!', info: 'i' }[ type ] || 'i' );
		icon.setAttribute( 'aria-hidden', 'true' );
		toast.appendChild( icon );
		toast.appendChild( el( 'span', 'stwp-toast-text', message ) );
		host.appendChild( toast );
		var closed = false;
		function close() {
			if ( closed ) {
				return;
			}
			closed = true;
			toast.classList.add( 'is-leaving' );
			window.setTimeout( function () {
				if ( toast.parentNode ) {
					toast.parentNode.removeChild( toast );
				}
			}, 220 );
		}
		toast.addEventListener( 'click', close );
		window.setTimeout( close, 'error' === type ? 7000 : 4000 );
		// Force a layout pass so the fade-in transitions (rAF does not fire in background tabs).
		void toast.offsetWidth;
		toast.classList.add( 'is-in' );
	}

	// Messages left by PHP after a redirect (admin-post handlers).
	function flashNotices() {
		document.querySelectorAll( '.stwp-flash' ).forEach( function ( node ) {
			var text = node.textContent.trim();
			if ( text ) {
				notice( text, node.getAttribute( 'data-type' ) || 'info' );
			}
			node.parentNode.removeChild( node );
		} );
	}

	// ─── Rendering ────────────────────────────────────────────────────────────

	function skel( className ) {
		return el( 'div', 'stwp-skeleton ' + ( className || '' ) );
	}

	// Placeholders shaped like the content they stand in for, so nothing jumps
	// when the real data arrives.
	function renderSkeleton() {
		var kpis = $( 'stwp-kpis' );
		if ( kpis ) {
			kpis.textContent = '';
			for ( var i = 0; i < 6; i++ ) {
				var card = el( 'div', 'stwp-kpi stwp-card is-skeleton' );
				card.appendChild( skel( 'stwp-skeleton-label' ) );
				card.appendChild( skel( 'stwp-skeleton-value' ) );
				card.appendChild( skel( 'stwp-skeleton-delta' ) );
				kpis.appendChild( card );
			}
		}

		var bar = $( 'stwp-statusbar' );
		if ( bar ) {
			bar.textContent = '';
			bar.appendChild( skel( 'stwp-skeleton-bar' ) );
		}
		var chips = $( 'stwp-chips' );
		if ( chips ) {
			chips.textContent = '';
			for ( var c = 0; c < 4; c++ ) {
				chips.appendChild( skel( 'stwp-skeleton-chip' ) );
			}
		}
		var analyzed = $( 'stwp-analyzed' );
		if ( analyzed ) {
			analyzed.textContent = '';
			analyzed.appendChild( skel( 'stwp-skeleton-text' ) );
		}

		var tbody = $( 'stwp-tbody' );
		if ( ! tbody ) {
			return;
		}
		renderTableHead();
		tbody.textContent = '';
		var rows = Math.min( state.perPage, compact ? 5 : 8 );
		for ( var r = 0; r < rows; r++ ) {
			var tr = el( 'tr', 'is-skeleton' );
			// Customer: name + email.
			var tdName = el( 'td' );
			tdName.appendChild( skel( 'stwp-skeleton-text stwp-skeleton-w140' ) );
			tdName.appendChild( skel( 'stwp-skeleton-text stwp-skeleton-sm stwp-skeleton-w180' ) );
			tr.appendChild( tdName );
			// Status pill.
			var tdStatus = el( 'td' );
			tdStatus.appendChild( skel( 'stwp-skeleton-pill' ) );
			tr.appendChild( tdStatus );
			// Health bar + number.
			var tdScore = el( 'td' );
			var scoreWrap = el( 'div', 'stwp-score' );
			scoreWrap.appendChild( skel( 'stwp-skeleton-scorebar' ) );
			scoreWrap.appendChild( skel( 'stwp-skeleton-text stwp-skeleton-w24' ) );
			tdScore.appendChild( scoreWrap );
			tr.appendChild( tdScore );
			// Last order, orders, LTV.
			[ 'stwp-skeleton-w76', 'stwp-skeleton-w20', 'stwp-skeleton-w64' ].forEach( function ( w ) {
				var td = el( 'td' );
				td.appendChild( skel( 'stwp-skeleton-text ' + w ) );
				tr.appendChild( td );
			} );
			tbody.appendChild( tr );
		}
	}

	function renderAll() {
		renderKpis();
		renderStatusBar();
		renderChips();
		renderTable();
		renderFootnote();
	}

	function deltaPct( current, prev ) {
		if ( prev === null || prev === undefined || Number( prev ) === 0 ) {
			return null;
		}
		return ( ( Number( current ) - Number( prev ) ) / Math.abs( Number( prev ) ) ) * 100;
	}

	function renderKpis() {
		var data = state.data;
		var box = $( 'stwp-kpis' );
		if ( ! box ) {
			return;
		}
		box.textContent = '';
		if ( ! data || ! data.kpis ) {
			return;
		}
		var k = data.kpis;
		var p = data.kpis_previous || {};

		var defs = [
			{ label: i18n.totalCustomers, tip: i18n.tipKpiCustomers, value: fmtNum( k.total_customers ), delta: deltaPct( k.total_customers, p.total_customers ) },
			{ label: i18n.orders, tip: i18n.tipKpiOrders, value: fmtNum( k.orders_count ), delta: deltaPct( k.orders_count, p.orders_count ) },
			{ label: i18n.revenue, tip: i18n.tipKpiRevenue, value: fmtMoney( k.total_revenue ), delta: deltaPct( k.total_revenue, p.total_revenue ) },
			{ label: i18n.aov, tip: i18n.tipKpiAov, value: fmtMoney( k.aov ), delta: deltaPct( k.aov, p.aov ) },
			{ label: i18n.repeatRate, tip: i18n.tipKpiRepeat, value: ( Number( k.repeat_rate ) || 0 ).toFixed( 1 ) + '%', delta: deltaPct( k.repeat_rate, p.repeat_rate ) },
			{ label: i18n.avgLtv, tip: i18n.tipKpiAvgLtv, value: fmtMoney( k.avg_ltv ), delta: deltaPct( k.avg_ltv, p.avg_ltv ) }
		];

		defs.forEach( function ( def ) {
			var card = el( 'div', 'stwp-kpi stwp-card' );
			var label = el( 'div', 'stwp-kpi-label', def.label );
			if ( def.tip ) {
				label.appendChild( helpIcon( def.tip ) );
			}
			card.appendChild( label );
			card.appendChild( el( 'div', 'stwp-kpi-value stwp-tnum', def.value ) );
			if ( def.delta !== null && isFinite( def.delta ) ) {
				var up = def.delta >= 0;
				var delta = el(
					'div',
					'stwp-kpi-delta ' + ( up ? 'is-up' : 'is-down' ),
					( up ? '▲ ' : '▼ ' ) + Math.abs( def.delta ).toFixed( 1 ) + '% ' + ( i18n.vsPrev || '' )
				);
				card.appendChild( delta );
			}
			box.appendChild( card );
		} );
	}

	function renderStatusBar() {
		var data = state.data;
		var bar = $( 'stwp-statusbar' );
		if ( ! bar ) {
			return;
		}
		bar.textContent = '';
		if ( ! data || ! data.customer_status ) {
			return;
		}
		var counts = data.customer_status;
		var total = STATUSES.reduce( function ( sum, s ) {
			return sum + ( counts[ s ] || 0 );
		}, 0 );
		if ( 0 === total ) {
			return;
		}
		STATUSES.forEach( function ( s ) {
			var pct = ( ( counts[ s ] || 0 ) / total ) * 100;
			if ( pct <= 0 ) {
				return;
			}
			var seg = el( 'div', 'stwp-statusbar-seg' );
			seg.style.width = pct + '%';
			seg.style.background = STATUS_COLORS[ s ];
			seg.title = ( i18n[ s ] || s ) + ': ' + ( counts[ s ] || 0 );
			bar.appendChild( seg );
		} );
	}

	function renderChips() {
		var data = state.data;
		var box = $( 'stwp-chips' );
		if ( ! box ) {
			return;
		}
		box.textContent = '';
		if ( ! data || ! data.customer_status ) {
			return;
		}
		STATUSES.forEach( function ( s ) {
			var count = data.customer_status[ s ] || 0;
			var chip = el( 'button', 'stwp-chip' + ( state.statusFilter === s ? ' is-active' : '' ) );
			chip.type = 'button';
			chip.setAttribute( 'data-stwp-tip', statusTip( s ) );
			chip.appendChild( el( 'span', 'stwp-chip-dot' ) ).style.background = STATUS_COLORS[ s ];
			chip.appendChild( el( 'span', null, ( i18n[ s ] || s ) + ' ' ) );
			chip.appendChild( el( 'span', 'stwp-chip-count stwp-tnum', fmtNum( count ) ) );
			chip.addEventListener( 'click', function () {
				state.statusFilter = state.statusFilter === s ? null : s;
				state.page = 1;
				renderChips();
				renderTable();
				syncUrl();
			} );
			box.appendChild( chip );
		} );

		var analyzed = $( 'stwp-analyzed' );
		var list = ( data.customer_health || [] ).length;
		if ( analyzed ) {
			analyzed.textContent = fmtNum( list ) + ' ' + ( i18n.customers || '' );
		}
	}

	function filteredCustomers() {
		var list = ( state.data && state.data.customer_health ) || [];
		var search = state.search.toLowerCase();
		return list.filter( function ( c ) {
			if ( state.statusFilter && statusKey( c.status ) !== state.statusFilter ) {
				return false;
			}
			if ( search ) {
				var hay = ( String( c.name || '' ) + ' ' + String( c.email || '' ) ).toLowerCase();
				if ( hay.indexOf( search ) === -1 ) {
					return false;
				}
			}
			return true;
		} );
	}

	function sortCustomers( list ) {
		var key = state.sortKey;
		if ( ! key ) {
			return list.slice();
		}
		var dir = state.sortDir === 'asc' ? 1 : -1;
		return list.slice().sort( function ( a, b ) {
			var av;
			var bv;
			if ( 'name' === key ) {
				av = String( a.name || '' ).toLowerCase();
				bv = String( b.name || '' ).toLowerCase();
				return av < bv ? -1 * dir : av > bv ? 1 * dir : 0;
			}
			if ( 'last_order_date' === key ) {
				av = a.last_order_date ? new Date( a.last_order_date ).getTime() : 0;
				bv = b.last_order_date ? new Date( b.last_order_date ).getTime() : 0;
			} else {
				av = Number( a[ key ] ) || 0;
				bv = Number( b[ key ] ) || 0;
			}
			return ( av - bv ) * dir;
		} );
	}

	var COLUMNS = [
		{ key: 'name', label: function () { return i18n.customer; }, sortable: true },
		{ key: 'status', label: function () { return i18n.status; }, sortable: false, tip: function () {
			var t = ( state.data && state.data.thresholds ) || {};
			return tpl( i18n.tipStatus, t.at_risk, t.churned );
		} },
		{ key: 'health_score', label: function () { return i18n.score; }, sortable: true, tip: function () { return i18n.tipScore; } },
		{ key: 'last_order_date', label: function () { return i18n.lastOrder; }, sortable: true },
		{ key: 'orders_count', label: function () { return i18n.ordersCol; }, sortable: true },
		{ key: 'ltv', label: function () { return i18n.ltv; }, sortable: true, tip: function () { return i18n.tipLtv; } }
	];

	function renderTableHead() {
		var thead = $( 'stwp-thead' );
		if ( ! thead ) {
			return;
		}
		thead.textContent = '';
		var tr = el( 'tr' );
		COLUMNS.forEach( function ( col ) {
			// The compact dashboard table is a preview: no sorting there.
			var sortable = col.sortable && ! compact;
			var th = el( 'th', sortable ? 'is-sortable' : null, col.label() );
			if ( col.tip && col.tip() ) {
				th.appendChild( helpIcon( col.tip() ) );
			}
			if ( sortable ) {
				// WordPress-style stacked triangles; the active direction is coloured.
				var sorted = state.sortKey === col.key;
				var ind = el( 'span', 'stwp-sort' + ( sorted ? ' is-' + state.sortDir : '' ) );
				ind.appendChild( el( 'span', 'stwp-sort-up' ) );
				ind.appendChild( el( 'span', 'stwp-sort-down' ) );
				ind.setAttribute( 'aria-hidden', 'true' );
				th.appendChild( ind );
				if ( sorted ) {
					th.classList.add( 'is-sorted' );
				}
				// Click cycle: desc → asc → no sorting.
				th.addEventListener( 'click', function () {
					if ( state.sortKey !== col.key ) {
						state.sortKey = col.key;
						state.sortDir = 'desc';
					} else if ( 'desc' === state.sortDir ) {
						state.sortDir = 'asc';
					} else {
						state.sortKey = null;
						state.sortDir = 'desc';
					}
					state.page = 1;
					renderTable();
					syncUrl();
				} );
			}
			tr.appendChild( th );
		} );
		thead.appendChild( tr );
	}

	function statusPill( status ) {
		var key = statusKey( status );
		var pill = el( 'span', 'stwp-pill stwp-pill-' + key, i18n[ key ] || key );
		var tip = statusTip( key );
		if ( tip ) {
			pill.setAttribute( 'data-stwp-tip', tip );
			pill.setAttribute( 'tabindex', '0' );
		}
		return pill;
	}

	function renderTable() {
		var tbody = $( 'stwp-tbody' );
		if ( ! tbody ) {
			return;
		}
		renderTableHead();
		tbody.textContent = '';

		var all = ( state.data && state.data.customer_health ) || [];
		var list = sortCustomers( filteredCustomers() );

		if ( 0 === list.length ) {
			var tr0 = el( 'tr' );
			var td0 = el( 'td', 'stwp-empty', all.length ? i18n.noResults : i18n.noData );
			td0.colSpan = COLUMNS.length;
			tr0.appendChild( td0 );
			tbody.appendChild( tr0 );
			renderPager( 0 );
			return;
		}

		var pages = Math.max( 1, Math.ceil( list.length / state.perPage ) );
		if ( state.page > pages ) {
			state.page = pages;
		}
		var start = ( state.page - 1 ) * state.perPage;
		var rows = list.slice( start, start + state.perPage );

		rows.forEach( function ( c ) {
			var tr = el( 'tr', 'stwp-row' );
			tr.tabIndex = 0;

			var tdName = el( 'td' );
			var nameBox = el( 'div', 'stwp-cust' );
			nameBox.appendChild( el( 'div', 'stwp-cust-name', c.name ) );
			if ( c.email ) {
				nameBox.appendChild( el( 'div', 'stwp-cust-email', c.email ) );
			}
			tdName.appendChild( nameBox );
			tr.appendChild( tdName );

			var tdStatus = el( 'td' );
			tdStatus.appendChild( statusPill( c.status ) );
			tr.appendChild( tdStatus );

			var tdScore = el( 'td' );
			var scoreWrap = el( 'div', 'stwp-score' );
			var scoreBar = el( 'div', 'stwp-score-bar' );
			var scoreFill = el( 'div', 'stwp-score-fill' );
			scoreFill.style.width = Math.max( 0, Math.min( 100, Number( c.health_score ) || 0 ) ) + '%';
			scoreFill.style.background = scoreColor( Number( c.health_score ) || 0 );
			scoreBar.appendChild( scoreFill );
			scoreWrap.appendChild( scoreBar );
			scoreWrap.appendChild( el( 'span', 'stwp-score-num stwp-tnum', c.health_score ) );
			tdScore.appendChild( scoreWrap );
			tr.appendChild( tdScore );

			tr.appendChild( el( 'td', 'stwp-tnum', fmtDate( c.last_order_date ) ) );
			tr.appendChild( el( 'td', 'stwp-tnum', fmtNum( c.orders_count ) ) );
			tr.appendChild( el( 'td', 'stwp-tnum stwp-strong', fmtMoney( c.ltv ) ) );

			function open() {
				openDrawer( c );
			}
			tr.addEventListener( 'click', open );
			tr.addEventListener( 'keydown', function ( ev ) {
				if ( 'Enter' === ev.key || ' ' === ev.key ) {
					ev.preventDefault();
					open();
				}
			} );

			tbody.appendChild( tr );
		} );

		renderPager( list.length );
	}

	function renderPager( total ) {
		var pager = $( 'stwp-pager' );
		if ( ! pager ) {
			return;
		}
		pager.textContent = '';
		if ( 0 === total ) {
			return;
		}
		var pages = Math.max( 1, Math.ceil( total / state.perPage ) );

		// Left: rows per page.
		var left = el( 'label', 'stwp-pager-size' );
		left.appendChild( el( 'span', 'stwp-pager-label', i18n.perPage || 'Rows per page' ) );
		var select = el( 'select', 'stwp-select stwp-select-sm' );
		PER_PAGE_OPTIONS.forEach( function ( n ) {
			var opt = el( 'option', null, n );
			opt.value = String( n );
			opt.selected = n === state.perPage;
			select.appendChild( opt );
		} );
		select.addEventListener( 'change', function () {
			state.perPage = parseInt( select.value, 10 ) || 50;
			state.page = 1;
			renderTable();
			syncUrl();
		} );
		left.appendChild( select );
		pager.appendChild( left );

		// Right: previous / page x of y / next.
		var nav = el( 'div', 'stwp-pager-nav' );
		var prev = el( 'button', 'stwp-btn stwp-btn-secondary stwp-btn-sm', i18n.prev );
		prev.type = 'button';
		prev.disabled = state.page <= 1;
		prev.addEventListener( 'click', function () {
			state.page--;
			renderTable();
			syncUrl();
		} );

		var next = el( 'button', 'stwp-btn stwp-btn-secondary stwp-btn-sm', i18n.next );
		next.type = 'button';
		next.disabled = state.page >= pages;
		next.addEventListener( 'click', function () {
			state.page++;
			renderTable();
			syncUrl();
		} );

		var label = ( i18n.pageOf || '%1$s / %2$s' ).replace( '%1$s', state.page ).replace( '%2$s', pages );

		nav.appendChild( prev );
		nav.appendChild( el( 'span', 'stwp-pager-label stwp-tnum', label ) );
		nav.appendChild( next );
		pager.appendChild( nav );
	}

	function renderFootnote() {
		var note = $( 'stwp-footnote' );
		var data = state.data;
		if ( ! note || ! $( 'stwp-tbody' ) ) {
			return;
		}
		if ( ! data ) {
			note.textContent = '';
			return;
		}
		var text = i18n.statsNote || '';
		if ( data.thresholds ) {
			text += ' ' + ( i18n.thresholdsLine || 'At risk after %1$s days, churned after %2$s days.' ).replace( '%1$s', data.thresholds.at_risk ).replace( '%2$s', data.thresholds.churned );
		}
		note.textContent = text;
	}

	// ─── Drawer ───────────────────────────────────────────────────────────────

	function openDrawer( c ) {
		var drawer = $( 'stwp-drawer' );
		var overlay = $( 'stwp-drawer-overlay' );
		var inner = $( 'stwp-drawer-inner' );
		if ( ! drawer || ! overlay || ! inner ) {
			return;
		}
		inner.textContent = '';

		var head = el( 'div', 'stwp-drawer-head' );
		var initials = String( c.name || '?' )
			.split( /\s+/ )
			.map( function ( w ) {
				return w.charAt( 0 );
			} )
			.join( '' )
			.slice( 0, 2 )
			.toUpperCase();
		head.appendChild( el( 'div', 'stwp-avatar', initials ) );
		var headText = el( 'div' );
		headText.appendChild( el( 'div', 'stwp-drawer-name', c.name ) );
		if ( c.email ) {
			headText.appendChild( el( 'div', 'stwp-drawer-email', c.email ) );
		}
		head.appendChild( headText );
		var close = el( 'button', 'stwp-drawer-close', '×' );
		close.type = 'button';
		close.setAttribute( 'aria-label', 'Close' );
		close.addEventListener( 'click', closeDrawer );
		head.appendChild( close );
		inner.appendChild( head );

		var pillRow = el( 'div', 'stwp-drawer-pill' );
		pillRow.appendChild( statusPill( c.status ) );
		inner.appendChild( pillRow );

		// Loyalty score bar.
		var score = Number( c.health_score ) || 0;
		var scoreBlock = el( 'div', 'stwp-drawer-block' );
		var scoreLabel = el( 'div', 'stwp-drawer-label', ( i18n.healthScore || 'Loyalty score' ) + ': ' + score + '/100' );
		scoreLabel.appendChild( helpIcon( i18n.tipScore ) );
		scoreBlock.appendChild( scoreLabel );
		var bar = el( 'div', 'stwp-score-bar stwp-score-bar-lg' );
		var fill = el( 'div', 'stwp-score-fill' );
		fill.style.width = Math.max( 0, Math.min( 100, score ) ) + '%';
		fill.style.background = scoreColor( score );
		bar.appendChild( fill );
		scoreBlock.appendChild( bar );
		inner.appendChild( scoreBlock );

		// R / F / M tiles.
		var tiles = el( 'div', 'stwp-tiles' );
		[
			{ label: i18n.recency, tip: i18n.tipRecency, value: fmtNum( c.recency ) + ' ' + ( i18n.daysAgo || '' ) },
			{ label: i18n.frequency, tip: i18n.tipFrequency, value: fmtNum( c.orders_count ) + ' ' + ( i18n.ordersWord || '' ) },
			{ label: i18n.monetary, tip: i18n.tipMonetary, value: fmtMoney( c.ltv ) }
		].forEach( function ( t ) {
			var tile = el( 'div', 'stwp-tile' );
			var tileLabel = el( 'div', 'stwp-tile-label', t.label );
			tileLabel.appendChild( helpIcon( t.tip ) );
			tile.appendChild( tileLabel );
			tile.appendChild( el( 'div', 'stwp-tile-value stwp-tnum', t.value ) );
			tiles.appendChild( tile );
		} );
		inner.appendChild( tiles );

		// Details list.
		var details = el( 'div', 'stwp-drawer-details' );
		[
			[ i18n.registered, fmtDate( c.registered_date ) ],
			[ i18n.aov, fmtMoney( c.avg_order_value ), null, i18n.tipAov ],
			[ i18n.lastOrder, fmtDate( c.last_order_date ), lastOrderLink( c ) ]
		].forEach( function ( pair ) {
			var row = el( 'div', 'stwp-detail-row' );
			var rowLabel = el( 'span', 'stwp-detail-label', pair[ 0 ] );
			if ( pair[ 3 ] ) {
				rowLabel.appendChild( helpIcon( pair[ 3 ] ) );
			}
			row.appendChild( rowLabel );
			var value = el( 'span', 'stwp-detail-value stwp-tnum', pair[ 1 ] );
			if ( pair[ 2 ] ) {
				value.appendChild( document.createTextNode( ' ' ) );
				value.appendChild( pair[ 2 ] );
			}
			row.appendChild( value );
			details.appendChild( row );
		} );
		inner.appendChild( details );

		// Winback: coupon count joins the details; send and exclude follow below.
		inner.appendChild( winbackBlock( c, details ) );
		// Review requests: count joins the details too; "Ask for a review" below.
		inner.appendChild( reviewsBlock( c, details ) );

		// Recent orders (fetched on open, cached per customer for the page life).
		var ordersBlock = el( 'div', 'stwp-drawer-orders' );
		ordersBlock.appendChild( el( 'div', 'stwp-drawer-label', i18n.recentOrders || 'Recent orders' ) );
		var ordersBody = el( 'div', 'stwp-orders-body' );
		ordersBlock.appendChild( ordersBody );
		inner.appendChild( ordersBlock );
		loadOrders( c, ordersBody );

		overlay.hidden = false;
		drawer.classList.add( 'is-open' );
		drawer.setAttribute( 'aria-hidden', 'false' );
	}

	var ordersCache = {};

	function loadOrders( c, container ) {
		var id = parseInt( c.id, 10 );
		if ( ! id || ! cfg.ordersUrl ) {
			container.appendChild( el( 'p', 'stwp-muted', i18n.noOrders ) );
			return;
		}
		if ( ordersCache[ id ] ) {
			renderOrders( ordersCache[ id ], container );
			return;
		}
		for ( var i = 0; i < 3; i++ ) {
			var skRow = el( 'div', 'stwp-order-row is-skeleton' );
			skRow.appendChild( skel( 'stwp-skeleton-text stwp-skeleton-w40' ) );
			skRow.appendChild( skel( 'stwp-skeleton-text stwp-skeleton-w76' ) );
			skRow.appendChild( skel( 'stwp-skeleton-pill' ) );
			skRow.appendChild( skel( 'stwp-skeleton-text stwp-skeleton-w64' ) );
			container.appendChild( skRow );
		}
		window
			.fetch( cfg.ordersUrl + '?customer=' + encodeURIComponent( id ), { headers: { 'X-WP-Nonce': cfg.nonce } } )
			.then( function ( res ) {
				if ( ! res.ok ) {
					throw new Error( 'orders' );
				}
				return res.json();
			} )
			.then( function ( json ) {
				ordersCache[ id ] = json;
				if ( container.isConnected ) {
					renderOrders( json, container );
				}
			} )
			.catch( function () {
				container.textContent = '';
				container.appendChild( el( 'p', 'stwp-muted', i18n.ordersError ) );
			} );
	}

	// One row per order: #number (edit link) · date · status badge · total; "All orders" below.
	function renderOrders( data, container ) {
		container.textContent = '';
		var orders = ( data && data.orders ) || [];
		if ( ! orders.length ) {
			container.appendChild( el( 'p', 'stwp-muted', i18n.noOrders ) );
			return;
		}
		var list = el( 'div', 'stwp-orders' );
		orders.forEach( function ( o ) {
			var row = el( 'div', 'stwp-order-row' );
			var num = el( 'a', 'stwp-order-num', ( i18n.orderNo || '#%s' ).replace( '%s', o.number || o.id ) );
			if ( cfg.orderEditUrl && o.id ) {
				num.href = cfg.orderEditUrl + encodeURIComponent( o.id );
				num.target = '_blank';
				num.rel = 'noopener noreferrer';
				num.title = i18n.openOrder || '';
			}
			row.appendChild( num );
			row.appendChild( el( 'span', 'stwp-order-date stwp-tnum', fmtDate( o.date ) ) );
			row.appendChild( el( 'span', 'stwp-order-status stwp-order-status-' + ( o.status || 'other' ), o.status_label || o.status || '' ) );
			row.appendChild( el( 'span', 'stwp-order-total stwp-tnum', fmtMoney( o.total ) ) );
			list.appendChild( row );
		} );
		container.appendChild( list );
		if ( data.all_url ) {
			var all = el( 'a', 'stwp-link stwp-orders-all', ( i18n.allOrders || 'All orders' ) + ' →' );
			all.href = data.all_url;
			all.target = '_blank';
			all.rel = 'noopener noreferrer';
			container.appendChild( all );
		}
	}

	// "#123" → the order's edit screen in a new tab (HPOS or legacy URL comes from PHP).
	function lastOrderLink( c ) {
		var id = parseInt( c.last_order_id, 10 );
		if ( ! id || ! cfg.orderEditUrl ) {
			return null;
		}
		var a = el( 'a', 'stwp-detail-link', ( i18n.orderNo || '#%s' ).replace( '%s', id ) );
		a.href = cfg.orderEditUrl + encodeURIComponent( id );
		a.target = '_blank';
		a.rel = 'noopener noreferrer';
		a.title = i18n.openOrder || '';
		return a;
	}

	function closeDrawer() {
		var drawer = $( 'stwp-drawer' );
		if ( ! drawer ) {
			return;
		}
		$( 'stwp-drawer-overlay' ).hidden = true;
		drawer.classList.remove( 'is-open' );
		drawer.setAttribute( 'aria-hidden', 'true' );
	}


	// ─── Helpers for the email features ─────────────────────────────────────

	function fmtAgo( iso ) {
		var d = new Date( iso );
		if ( isNaN( d.getTime() ) ) {
			return '';
		}
		var mins = Math.round( ( Date.now() - d.getTime() ) / 60000 );
		if ( mins < 1 ) {
			return 'just now';
		}
		if ( mins < 60 ) {
			return mins + ' min ago';
		}
		var hours = Math.round( mins / 60 );
		if ( hours < 24 ) {
			return hours + ' h ago';
		}
		return fmtDate( iso );
	}

	// Emails are sent from the store's own mail: no cost to show.
	function freeLine() {
		return el( 'span', 'stwp-muted stwp-small stwp-free-line', i18n.mailFreeManual || '' );
	}

	// ─── Winback ─────────────────────────────────────────────────────────────

	var wb = cfg.winback || {};

	// fetch → { ok, status, json } (json may be null on a non-JSON body).
	function wbFetch( url, method, body ) {
		var opts = { method: method || 'GET', headers: { 'X-WP-Nonce': cfg.nonce } };
		if ( body ) {
			opts.headers[ 'Content-Type' ] = 'application/json';
			opts.body = JSON.stringify( body );
		}
		return window.fetch( url, opts ).then( function ( res ) {
			return res.json().catch( function () {
				return null;
			} ).then( function ( json ) {
				return { ok: res.ok, status: res.status, json: json };
			} );
		} );
	}

	function wbMessage( r, fallback ) {
		return r && r.json && r.json.message ? r.json.message : ( fallback || i18n.loadError || 'Error' );
	}

	function wbStateLabel( state ) {
		var map = {
			sent: i18n.wbStateSent,
			redeemed: i18n.wbStateRedeemed,
			expired: i18n.wbStateExpired,
			failed: i18n.wbStateFailed,
			deleted: i18n.wbStateDeleted
		};
		return map[ state ] || state;
	}

	function wbStatePill( state ) {
		var cls = { sent: 'stwp-pill-sent', redeemed: 'stwp-pill-healthy', expired: 'stwp-pill-prospect', failed: 'stwp-pill-churned', deleted: 'stwp-pill-prospect' };
		return el( 'span', 'stwp-pill ' + ( cls[ state ] || 'stwp-pill-prospect' ), wbStateLabel( state ) );
	}

	function wbBusy( btn, busy, label ) {
		if ( ! btn ) {
			return;
		}
		btn.disabled = busy;
		btn.classList.toggle( 'is-busy', busy );
		if ( label ) {
			var span = btn.querySelector( 'span:not(.dashicons)' );
			if ( span ) {
				span.textContent = label;
			}
		}
	}

	var wbState = { page: 1, perPage: 50, status: 'redeemed' }; // the list opens on what brought money back

	function wbScreen() {
		var tbody = $( 'stwp-wb-tbody' );
		if ( ! tbody ) {
			return;
		}
		var previewBtn = $( 'stwp-wb-preview-btn' );
		if ( previewBtn ) {
			previewBtn.addEventListener( 'click', wbMailPreview );
		}
		var modal = $( 'stwp-wb-mail-preview' );
		var closeModal = function () {
			if ( modal ) {
				modal.hidden = true;
				document.body.classList.remove( 'stwp-modal-open' );
			}
		};
		if ( modal ) {
			modal.addEventListener( 'click', function ( ev ) {
				if ( ev.target === modal ) {
					closeModal();
				}
			} );
			$( 'stwp-wb-mail-close' ).addEventListener( 'click', closeModal );
			document.addEventListener( 'keydown', function ( ev ) {
				if ( 'Escape' === ev.key ) {
					closeModal();
				}
			} );
		}
		var filter = $( 'stwp-wb-filter' );
		function setFilter( status ) {
			if ( filter ) {
				filter.querySelectorAll( '.stwp-chip' ).forEach( function ( c ) {
					c.classList.toggle( 'is-active', c.getAttribute( 'data-status' ) === status );
				} );
			}
			wbState.status = status || 'all';
			wbState.page = 1;
			wbLoadCoupons();
		}
		if ( filter ) {
			filter.querySelectorAll( '.stwp-chip' ).forEach( function ( chip ) {
				chip.addEventListener( 'click', function () {
					setFilter( chip.getAttribute( 'data-status' ) || 'all' );
				} );
			} );
		}
		// "See the failed coupons" in the status line: filter and scroll to the table.
		document.querySelectorAll( '.stwp-wb-jump' ).forEach( function ( link ) {
			link.addEventListener( 'click', function ( ev ) {
				ev.preventDefault();
				setFilter( link.getAttribute( 'data-status' ) || 'all' );
				var card = $( 'stwp-wb-coupons' );
				if ( card && card.scrollIntoView ) {
					card.scrollIntoView( { behavior: 'smooth', block: 'start' } );
				}
			} );
		} );
		wbLoadCoupons();
	}

	// Render the email with whatever is in the subject / intro fields right now.
	function wbMailPreview() {
		var btn = $( 'stwp-wb-preview-btn' );
		var box = $( 'stwp-wb-mail-preview' );
		var host = $( 'stwp-wb-mail-body' );
		var subjectEl = $( 'stwp-wb-mail-subject' );
		var subject = $( 'stotoswp_wb_subject' );
		var heading = $( 'stotoswp_wb_heading' );
		var message = $( 'stotoswp_wb_message' );
		if ( ! box || ! host ) {
			return;
		}
		wbBusy( btn, true );
		wbFetch( wb.mailPreviewUrl, 'POST', {
			subject: subject ? subject.value : '',
			heading: heading ? heading.value : '',
			message: message ? message.value : ''
		} ).then( function ( r ) {
			wbBusy( btn, false );
			if ( ! r.ok ) {
				notice( wbMessage( r ), 'error' );
				return;
			}
			subjectEl.textContent = r.json.subject || '';
			// The HTML is built server-side from our own template with every value
			// escaped. It is parsed into inert nodes (DOMParser never runs scripts)
			// and shown as plain DOM; links are display-only.
			var doc = new window.DOMParser().parseFromString( r.json.html || '', 'text/html' );
			var wrapDoc = el( 'div', 'stwp-wb-mail-doc' );
			wrapDoc.setAttribute( 'style', doc.body.getAttribute( 'style' ) || '' );
			Array.prototype.slice.call( doc.body.childNodes ).forEach( function ( node ) {
				wrapDoc.appendChild( document.importNode( node, true ) );
			} );
			wrapDoc.querySelectorAll( 'script, style, iframe, object, embed, form' ).forEach( function ( node ) {
				node.parentNode.removeChild( node );
			} );
			wrapDoc.querySelectorAll( 'a' ).forEach( function ( a ) {
				a.removeAttribute( 'href' );
				a.setAttribute( 'role', 'link' );
			} );
			host.textContent = '';
			host.appendChild( wrapDoc );
			host.scrollTop = 0;
			box.hidden = false;
			document.body.classList.add( 'stwp-modal-open' );
		} ).catch( function () {
			wbBusy( btn, false );
			notice( i18n.loadError, 'error' );
		} );
	}

	function wbLoadCoupons() {
		var tbody = $( 'stwp-wb-tbody' );
		if ( ! tbody ) {
			return;
		}
		tbody.textContent = '';
		for ( var r = 0; r < 3; r++ ) {
			var tr = el( 'tr', 'is-skeleton' );
			for ( var c = 0; c < 7; c++ ) {
				var td = el( 'td' );
				td.appendChild( skel( 'stwp-skeleton-text stwp-skeleton-w76' ) );
				tr.appendChild( td );
			}
			tbody.appendChild( tr );
		}
		var url = wb.couponsUrl + '?page=' + wbState.page + '&per_page=' + wbState.perPage + '&status=' + encodeURIComponent( wbState.status );
		wbFetch( url ).then( function ( r ) {
			if ( ! r.ok ) {
				tbody.textContent = '';
				notice( wbMessage( r, i18n.wbLoadError ), 'error' );
				return;
			}
			wbRenderRows( r.json.rows || [] );
			wbRenderPager( r.json.total || 0, r.json.pages || 1 );
			wbRenderStats( r.json.stats || null );
		} ).catch( function () {
			tbody.textContent = '';
			notice( i18n.wbLoadError, 'error' );
		} );
	}

	function wbRenderStats( s ) {
		if ( ! s ) {
			return;
		}
		var map = { 'stwp-wb-stat-issued': fmtNum( s.issued ), 'stwp-wb-stat-redeemed': fmtNum( s.redeemed ), 'stwp-wb-stat-rate': ( Number( s.rate ) || 0 ).toFixed( 1 ) + '%', 'stwp-wb-stat-revenue': s.revenue_text || fmtMoney( s.revenue ) };
		var revenueEl = $( 'stwp-wb-stat-revenue' );
		if ( revenueEl ) {
			revenueEl.classList.toggle( 'is-positive', ( Number( s.revenue ) || 0 ) > 0 );
		}
		var pendingEl = $( 'stwp-wb-stat-pending' );
		if ( pendingEl ) {
			pendingEl.hidden = ! s.pending_text;
			if ( s.pending_text ) {
				pendingEl.textContent = ( i18n.wbAwaiting || 'Awaiting +%s' ).replace( '%s', s.pending_text );
			}
		}
		Object.keys( map ).forEach( function ( id ) {
			var node = $( id );
			if ( node ) {
				node.textContent = map[ id ];
			}
		} );
	}

	function wbRenderRows( rows ) {
		var tbody = $( 'stwp-wb-tbody' );
		tbody.textContent = '';
		if ( ! rows.length ) {
			var tr0 = el( 'tr' );
			var td0 = el( 'td', 'stwp-empty', i18n.wbEmpty );
			td0.colSpan = 7;
			tr0.appendChild( td0 );
			tbody.appendChild( tr0 );
			return;
		}
		rows.forEach( function ( row ) {
			var tr = el( 'tr' );
			var tdName = el( 'td' );
			tdName.appendChild( el( 'div', 'stwp-strong', row.name || row.email ) );
			tdName.appendChild( el( 'div', 'stwp-muted stwp-small', row.email ) );
			tr.appendChild( tdName );
			var tdCode = el( 'td', 'stwp-tnum' );
			tdCode.appendChild( el( 'code', 'stwp-wb-code', row.coupon_code ) );
			var discountText = 'fixed_cart' === row.discount_type ? fmtMoney( row.discount_amount ) : row.discount_percent + '%';
			tdCode.appendChild( el( 'div', 'stwp-muted stwp-small', discountText + ( row.min_amount > 0 ? ' · ' + fmtMoney( row.min_amount ) : '' ) ) );
			tr.appendChild( tdCode );
			var tdSent = el( 'td', 'stwp-tnum' );
			tdSent.appendChild( el( 'div', '', fmtDate( row.issued_at ) ) );
			tdSent.appendChild( el( 'div', 'stwp-muted stwp-small', row.expires_at ? ( i18n.wbExpiresOn || '%s' ).replace( '%s', fmtDate( row.expires_at ) ) : ( i18n.wbNoExpiry || '' ) ) );
			tr.appendChild( tdSent );
			tr.appendChild( el( 'td', 'stwp-tnum' + ( row.redeemed_at ? '' : ' stwp-muted' ), row.redeemed_at ? fmtDate( row.redeemed_at ) : '–' ) );
			var tdState = el( 'td' );
			tdState.appendChild( wbStatePill( row.state ) );
			if ( 'redeemed' === row.state && row.order_id ) {
				var link = el( 'a', 'stwp-detail-link', ( i18n.wbOrder || 'Order' ) + ' #' + row.order_id + ' · ' + fmtMoney( row.order_total ) );
				if ( row.order_url ) {
					link.href = row.order_url;
					link.target = '_blank';
					link.rel = 'noopener';
				}
				tdState.appendChild( el( 'div', 'stwp-small' ) ).appendChild( link );
			} else if ( 'failed' === row.state && row.error_message ) {
				tdState.appendChild( el( 'div', 'stwp-muted stwp-small', row.error_message ) );
			}
			tr.appendChild( tdState );
			tr.appendChild( el( 'td', 'stwp-muted', 'auto' === row.source ? i18n.wbSourceAuto : i18n.wbSourceManual ) );
			// Current state plus the action, confirmed in a bubble.
			var tdAct = el( 'td', 'stwp-wb-actions' );
			var statePill = el( 'span', 'stwp-pill' );
			var toggle = el( 'button', 'stwp-btn stwp-btn-secondary stwp-btn-sm' );
			toggle.type = 'button';
			var paint = function () {
				statePill.className = 'stwp-pill ' + ( row.excluded ? 'stwp-pill-prospect' : 'stwp-pill-healthy' );
				statePill.textContent = row.excluded ? i18n.wbExcludedPill : i18n.wbReceiving;
				toggle.textContent = row.excluded ? i18n.wbIncludeShort : i18n.wbExcludeShort;
				tr.classList.toggle( 'is-excluded', !! row.excluded );
			};
			paint();
			toggle.addEventListener( 'click', function ( ev ) {
				ev.stopPropagation();
				var excluding = ! row.excluded;
				popconfirm( toggle, {
					title: ( excluding ? i18n.wbExcludeTitle : i18n.wbIncludeTitle || '%s' ).replace( '%s', row.email ),
					text: excluding ? i18n.wbExcludeText : i18n.wbIncludeText,
					onConfirm: function () {
						wbOptout( row.email, excluding, function ( excluded ) {
							row.excluded = excluded;
							paint();
						} );
					}
				} );
			} );
			tdAct.appendChild( statePill );
			tdAct.appendChild( toggle );
			tr.appendChild( tdAct );
			tr.classList.toggle( 'is-excluded', !! row.excluded );
			tbody.appendChild( tr );
		} );
	}

	function wbRenderPager( total, pages ) {
		var pager = $( 'stwp-wb-pager' );
		if ( ! pager ) {
			return;
		}
		pager.textContent = '';
		if ( ! total ) {
			return;
		}
		// Same shape as the Customer Health pager: rows per page on the left, navigation on the right.
		var left = el( 'label', 'stwp-pager-size' );
		left.appendChild( el( 'span', 'stwp-pager-label', i18n.perPage || 'Rows per page' ) );
		var select = el( 'select', 'stwp-select stwp-select-sm' );
		PER_PAGE_OPTIONS.forEach( function ( n ) {
			var opt = el( 'option', null, n );
			opt.value = String( n );
			opt.selected = n === wbState.perPage;
			select.appendChild( opt );
		} );
		select.addEventListener( 'change', function () {
			wbState.perPage = parseInt( select.value, 10 ) || 50;
			wbState.page = 1;
			wbLoadCoupons();
		} );
		left.appendChild( select );
		pager.appendChild( left );

		var nav = el( 'div', 'stwp-pager-nav' );
		var prev = el( 'button', 'stwp-btn stwp-btn-secondary stwp-btn-sm', i18n.prev );
		prev.type = 'button';
		prev.disabled = wbState.page <= 1;
		prev.addEventListener( 'click', function () {
			wbState.page--;
			wbLoadCoupons();
		} );
		var next = el( 'button', 'stwp-btn stwp-btn-secondary stwp-btn-sm', i18n.next );
		next.type = 'button';
		next.disabled = wbState.page >= pages;
		next.addEventListener( 'click', function () {
			wbState.page++;
			wbLoadCoupons();
		} );
		nav.appendChild( prev );
		nav.appendChild( el( 'span', 'stwp-pager-label stwp-tnum', ( i18n.pageOf || '%1$s / %2$s' ).replace( '%1$s', wbState.page ).replace( '%2$s', pages ) ) );
		nav.appendChild( next );
		pager.appendChild( nav );
	}

	function wbOptout( email, excluded, done ) {
		wbFetch( wb.optoutUrl, 'POST', { email: email, excluded: excluded } ).then( function ( r ) {
			if ( ! r.ok ) {
				notice( wbMessage( r ), 'error' );
				return;
			}
			done( !! r.json.excluded );
		} ).catch( function () {
			notice( i18n.loadError, 'error' );
		} );
	}

	// Manual send: a modal with the coupon parameters, prefilled from the settings.

	// Drawer entry point: one customer, then refresh the drawer block.
	function wbSendModal( c, state, body ) {
		wbCouponModal( {
			customers: [ { id: c.id, name: c.name, email: state.email || c.email || '' } ],
			afterSend: function ( res ) {
				var row = res.rows && res.rows[0];
				if ( row ) {
					notice( ( i18n.wbSentNotice || '%s' ).replace( '%s', row.coupon_code ), 'success' );
				}
				wbFetch( wb.customerUrl + '?customer=' + encodeURIComponent( c.id ) ).then( function ( r2 ) {
					if ( r2.ok ) {
						wbRenderDrawer( c, r2.json, body );
					}
				} );
			}
		} );
	}

	// The coupon form. With several customers every one gets the same offer and
	// their own code (CODE-<id>); emails go out one by one with a progress bar.
	function wbCouponModal( opts ) {
		var customers = ( opts && opts.customers ) || [];
		var batch = customers.length > 1;
		var c = customers[0] || {};
		var d = wb.defaults || {};
		var overlay = el( 'div', 'stwp-modal-overlay' );
		var modal = el( 'div', 'stwp-modal stwp-modal-form' );
		modal.setAttribute( 'role', 'dialog' );
		modal.setAttribute( 'aria-modal', 'true' );

		var head = el( 'div', 'stwp-modal-head' );
		head.appendChild( el( 'h2', 'stwp-modal-title', i18n.wbModalTitle || 'Send coupon' ) );
		var close = el( 'button', 'stwp-drawer-close', '×' );
		close.type = 'button';
		close.setAttribute( 'aria-label', 'Close' );
		head.appendChild( close );
		modal.appendChild( head );

		var form = el( 'form', 'stwp-modal-body stwp-wb-form' );
		form.setAttribute( 'novalidate', 'novalidate' ); // our validate() explains errors in one place

		// Who gets it: one customer, or the recipients count with the first names.
		var card = el( 'div', 'stwp-wb-customer' );
		card.appendChild( el( 'div', 'stwp-avatar', batch ? String( customers.length ) : ( c.name || c.email || '?' ).trim().charAt( 0 ).toUpperCase() ) );
		var who = el( 'div' );
		if ( batch ) {
			who.appendChild( el( 'div', 'stwp-strong', ( i18n.wbRecipients || '%s recipients' ).replace( '%s', fmtNum( customers.length ) ) ) );
			var names = customers.slice( 0, 4 ).map( function ( r ) { return r.name || r.email; } ).join( ', ' ) + ( customers.length > 4 ? ' …' : '' );
			who.appendChild( el( 'div', 'stwp-muted stwp-small', names ) );
		} else {
			who.appendChild( el( 'div', 'stwp-strong', c.name || c.email ) );
			who.appendChild( el( 'div', 'stwp-muted stwp-small', c.email || '' ) );
		}
		card.appendChild( who );
		form.appendChild( card );

		// Manual sends use the store's own email: free.
		var costP = el( 'p', 'stwp-wb-cost' );
		costP.appendChild( freeLine() );
		form.appendChild( costP );

		function field( labelText, control, hint ) {
			var f = el( 'div', 'stwp-field' );
			var l = el( 'label', 'stwp-field-label', labelText );
			f.appendChild( l );
			f.appendChild( control );
			if ( hint ) {
				f.appendChild( el( 'p', 'stwp-muted stwp-small', hint ) );
			}
			return f;
		}
		function input( type, value, cls ) {
			var i = el( 'input', 'stwp-input' + ( cls ? ' ' + cls : '' ) );
			i.type = type;
			i.value = value;
			return i;
		}
		function group( ctrl, unit ) {
			var g = el( 'span', 'stwp-input-group' );
			g.appendChild( ctrl );
			var u = el( 'span', 'stwp-input-unit', unit );
			g.appendChild( u );
			g.unit = u;
			return g;
		}
		function switchRow( text, checked ) {
			var l = el( 'label', 'stwp-check stwp-switch-inline' );
			var i = el( 'input', 'stwp-toggle-input' );
			i.type = 'checkbox';
			i.checked = checked;
			l.appendChild( i );
			l.appendChild( el( 'span', 'stwp-toggle stwp-toggle-sm' ) );
			l.appendChild( el( 'span', null, text ) );
			l.input = i;
			return l;
		}
		function genCode( pct ) {
			return ( wb.codePrefix || '' ) + 'WINBACK' + ( pct > 0 ? pct : '' ) + '-' + ( batch ? '' : ( c.id || 0 ) + '-' ) + Math.floor( Date.now() / 1000 ).toString( 36 ).toUpperCase();
		}

		// Code + Generate.
		var pct = Number( d.discount ) || 15;
		var codeInput = input( 'text', genCode( pct ) );
		codeInput.setAttribute( 'maxlength', '60' );
		var codeRow = el( 'div', 'stwp-wb-code-row' );
		codeRow.appendChild( codeInput );
		var gen = el( 'button', 'stwp-btn stwp-btn-secondary', i18n.wbGenerate || 'Generate' );
		gen.type = 'button';
		gen.addEventListener( 'click', function () {
			codeInput.value = genCode( 'percent' === type ? Math.round( Number( amountInput.value ) || pct ) : 0 );
		} );
		codeRow.appendChild( gen );
		var codeHint = el( 'p', 'stwp-muted stwp-small' );
		var codeField = field( i18n.wbCode || 'Coupon code', codeRow );
		if ( batch ) {
			var paintHint = function () {
				codeHint.textContent = ( i18n.wbEachCode || '%s' ).replace( '%s', codeInput.value.trim() + '-<id>' );
			};
			codeInput.addEventListener( 'input', paintHint );
			gen.addEventListener( 'click', paintHint );
			paintHint();
			codeField.appendChild( codeHint );
		}
		form.appendChild( codeField );

		// Discount type (segmented).
		var type = 'percent';
		var seg = el( 'div', 'stwp-segmented' );
		var segPct = el( 'button', 'stwp-segment is-active', i18n.wbPercent || 'Percentage' );
		var segFix = el( 'button', 'stwp-segment', i18n.wbFixed || 'Fixed amount' );
		segPct.type = 'button';
		segFix.type = 'button';
		seg.appendChild( segPct );
		seg.appendChild( segFix );
		form.appendChild( field( i18n.wbType || 'Discount type', seg ) );

		// Amount.
		var amountInput = input( 'number', pct );
		amountInput.setAttribute( 'min', '0.01' );
		amountInput.setAttribute( 'step', 'any' );
		var amountGroup = group( amountInput, '%' );
		var amountField = field( i18n.wbAmountPct || 'Discount', amountGroup );
		var grid = el( 'div', 'stwp-wb-form-grid' );
		grid.appendChild( amountField );
		function setType( t ) {
			type = t;
			segPct.classList.toggle( 'is-active', 'percent' === t );
			segFix.classList.toggle( 'is-active', 'fixed_cart' === t );
			amountGroup.unit.textContent = 'percent' === t ? '%' : ( wb.currency || '' );
			amountField.firstChild.textContent = 'percent' === t ? ( i18n.wbAmountPct || 'Discount' ) : ( i18n.wbAmountFixed || 'Discount amount' );
			amountInput.setAttribute( 'max', 'percent' === t ? '100' : '1000000' );
		}
		segPct.addEventListener( 'click', function () { setType( 'percent' ); } );
		segFix.addEventListener( 'click', function () { setType( 'fixed_cart' ); } );

		// Minimum order, expiry, usage limit.
		var minInput = input( 'number', Number( d.minAmount ) || 0 );
		minInput.setAttribute( 'min', '0' );
		minInput.setAttribute( 'step', 'any' );
		grid.appendChild( field( i18n.wbMinOrder || 'Minimum order', group( minInput, wb.currency || '' ) ) );

		var exp = new Date();
		exp.setDate( exp.getDate() + ( Number( d.validDays ) || 30 ) );
		var pad = function ( n ) { return ( n < 10 ? '0' : '' ) + n; };
		var expInput = input( 'date', exp.getFullYear() + '-' + pad( exp.getMonth() + 1 ) + '-' + pad( exp.getDate() ) );
		// Native date inputs ignore placeholders: overlay the hint while the value is empty.
		var expWrap = el( 'span', 'stwp-input-group stwp-date-group' );
		expWrap.appendChild( expInput );
		var expHint = el( 'span', 'stwp-input-hint', i18n.wbExpiryHint || '' );
		expWrap.appendChild( expHint );
		var paintExp = function () {
			expWrap.classList.toggle( 'is-empty', '' === expInput.value );
		};
		expInput.addEventListener( 'input', paintExp );
		expInput.addEventListener( 'change', paintExp );
		paintExp();
		var expField = field( i18n.wbExpiry || 'Expiry date', expWrap );

		var usageInput = input( 'number', 1 );
		usageInput.setAttribute( 'min', '0' );
		usageInput.setAttribute( 'step', '1' );
		usageInput.setAttribute( 'placeholder', i18n.wbUsageHint || '' );
		grid.appendChild( field( i18n.wbUsage || 'Usage limit', usageInput ) );
		form.appendChild( grid );
		form.appendChild( expField );

		var individual = switchRow( i18n.wbIndividual || 'Individual use only', true );
		var freeShip = switchRow( i18n.wbFreeShip || 'Grant free shipping', false );
		form.appendChild( individual );
		form.appendChild( freeShip );
		modal.appendChild( form );

		// Footer.
		var foot = el( 'div', 'stwp-modal-foot' );
		var cancel = el( 'button', 'stwp-btn stwp-btn-secondary', i18n.wbCancel || 'Cancel' );
		cancel.type = 'button';
		var sendLabel = batch ? ( i18n.wbSendTo || 'Send to %s customers' ).replace( '%s', fmtNum( customers.length ) ) : ( i18n.wbSendBtn || 'Send coupon' );
		var send = el( 'button', 'stwp-btn stwp-btn-primary', sendLabel );
		send.type = 'submit';
		send.setAttribute( 'form', 'stwp-wb-send-form' );
		form.id = 'stwp-wb-send-form';
		foot.appendChild( cancel );
		foot.appendChild( send );
		modal.appendChild( foot );
		overlay.appendChild( modal );
		document.body.appendChild( overlay );
		document.body.classList.add( 'stwp-modal-open' );
		codeInput.focus();

		var sending = false;
		function closeModal() {
			if ( sending ) {
				return; // the batch is in flight; the summary offers Close when it ends
			}
			if ( overlay.parentNode ) {
				overlay.parentNode.removeChild( overlay );
			}
			if ( ! document.querySelector( '.stwp-modal-overlay' ) ) {
				document.body.classList.remove( 'stwp-modal-open' );
			}
			document.removeEventListener( 'keydown', onKey );
		}
		function onKey( ev ) {
			if ( 'Escape' === ev.key && overlay === document.querySelector( '.stwp-modal-overlay:last-of-type' ) ) {
				closeModal();
			}
		}
		document.addEventListener( 'keydown', onKey );
		close.addEventListener( 'click', closeModal );
		cancel.addEventListener( 'click', closeModal );
		overlay.addEventListener( 'click', function ( ev ) {
			if ( ev.target === overlay ) {
				closeModal();
			}
		} );

		// Validation: mark the first bad field, explain in the notice, stop.
		var errorBox = el( 'p', 'stwp-modal-error' );
		errorBox.hidden = true;
		foot.insertBefore( errorBox, foot.firstChild );
		function invalid( inputEl, message ) {
			form.querySelectorAll( '.is-invalid' ).forEach( function ( n ) {
				n.classList.remove( 'is-invalid' );
			} );
			inputEl.classList.add( 'is-invalid' );
			inputEl.focus();
			errorBox.textContent = message;
			errorBox.hidden = false;
			return false;
		}
		function validate() {
			var code = codeInput.value.trim();
			if ( ! /^[A-Za-z0-9_-]{3,60}$/.test( code ) ) {
				return invalid( codeInput, i18n.wbErrCode );
			}
			var amount = parseFloat( amountInput.value );
			if ( 'percent' === type && ( isNaN( amount ) || amount < 1 || amount > 100 ) ) {
				return invalid( amountInput, i18n.wbErrPercent );
			}
			if ( 'fixed_cart' === type && ( isNaN( amount ) || amount <= 0 ) ) {
				return invalid( amountInput, i18n.wbErrFixed );
			}
			if ( '' !== minInput.value.trim() && ( isNaN( parseFloat( minInput.value ) ) || parseFloat( minInput.value ) < 0 ) ) {
				return invalid( minInput, i18n.wbErrMin );
			}
			if ( '' !== usageInput.value.trim() && ! /^\d+$/.test( usageInput.value.trim() ) ) {
				return invalid( usageInput, i18n.wbErrUsage );
			}
			if ( '' !== expInput.value ) {
				var today = new Date();
				var todayStr = today.getFullYear() + '-' + pad( today.getMonth() + 1 ) + '-' + pad( today.getDate() );
				if ( expInput.value < todayStr ) {
					return invalid( expInput, i18n.wbErrExpiry );
				}
			}
			form.querySelectorAll( '.is-invalid' ).forEach( function ( n ) {
				n.classList.remove( 'is-invalid' );
			} );
			errorBox.hidden = true;
			return true;
		}

		form.addEventListener( 'submit', function ( ev ) {
			ev.preventDefault();
			if ( ! validate() ) {
				return;
			}
			var base = codeInput.value.trim();
			var payloadBase = {
				discount_type: type,
				amount: Number( amountInput.value ) || 0,
				min_amount: '' === minInput.value.trim() ? 0 : Number( minInput.value ),
				expires: expInput.value || '',
				usage_limit: '' === usageInput.value ? 0 : Math.max( 0, parseInt( usageInput.value, 10 ) || 0 ),
				individual_use: individual.input.checked,
				free_shipping: freeShip.input.checked
			};
			function payloadFor( cu ) {
				var p = {};
				Object.keys( payloadBase ).forEach( function ( k ) { p[ k ] = payloadBase[ k ]; } );
				p.customer = Number( cu.id );
				p.code = batch ? base + '-' + cu.id : base;
				return p;
			}
			var results = { sent: 0, skipped: 0, failed: 0, rows: [] };

			if ( ! batch ) {
				wbBusy( send, true, i18n.wbSending );
				wbFetch( wb.sendUrl, 'POST', payloadFor( c ) ).then( function ( r ) {
					if ( ! r.ok ) {
						wbBusy( send, false, sendLabel );
						errorBox.textContent = wbMessage( r );
						errorBox.hidden = false;
						return;
					}
					results.sent = 1;
					results.rows.push( r.json.row );
					closeModal();
					if ( opts.afterSend ) {
						opts.afterSend( results );
					}
				} ).catch( function () {
					wbBusy( send, false, sendLabel );
					notice( i18n.loadError, 'error' );
				} );
				return;
			}

			// Batch: one request per customer, progress in the footer, summary at the end.
			sending = true;
			send.disabled = true;
			cancel.disabled = true;
			close.disabled = true;
			form.querySelectorAll( 'input, button' ).forEach( function ( n ) { n.disabled = true; } );
			var prog = el( 'div', 'stwp-wb-progress' );
			var progText = el( 'span', 'stwp-wb-progress-text stwp-tnum' );
			var progBar = el( 'span', 'stwp-wb-progress-bar' );
			var progFill = el( 'span', 'stwp-wb-progress-fill' );
			progBar.appendChild( progFill );
			prog.appendChild( progText );
			prog.appendChild( progBar );
			foot.insertBefore( prog, foot.firstChild );
			errorBox.hidden = true;
			var i = 0;
			function finish() {
				sending = false;
				progText.textContent = ( i18n.wbBatchDone || '%1$s sent, %2$s skipped, %3$s failed.' )
					.replace( '%1$s', fmtNum( results.sent ) ).replace( '%2$s', fmtNum( results.skipped ) ).replace( '%3$s', fmtNum( results.failed ) )
					+ ( results.skipped ? ' ' + ( i18n.wbBatchSkipped || '' ) : '' );
				progFill.style.width = '100%';
				cancel.disabled = false;
				close.disabled = false;
				cancel.textContent = i18n.wbClose || 'Close';
				send.style.display = 'none'; // .stwp-btn sets display, so [hidden] alone would not hide it
				notice( progText.textContent, results.failed ? 'error' : 'success' );
				if ( opts.afterSend ) {
					opts.afterSend( results );
				}
			}
			function next() {
				if ( i >= customers.length ) {
					finish();
					return;
				}
				var cu = customers[ i ];
				i++;
				progText.textContent = ( i18n.wbProgress || '%1$s / %2$s' ).replace( '%1$s', fmtNum( i ) ).replace( '%2$s', fmtNum( customers.length ) );
				progFill.style.width = Math.round( ( ( i - 1 ) / customers.length ) * 100 ) + '%';
				wbFetch( wb.sendUrl, 'POST', payloadFor( cu ) ).then( function ( r ) {
					if ( r.ok ) {
						results.sent++;
						results.rows.push( r.json.row );
						next();
						return;
					}
					if ( 409 === r.status ) {
						results.skipped++; // cooldown, opted out or no email: not an error
						next();
						return;
					}
					results.failed++;
					next();
				} ).catch( function () {
					results.failed++;
					next();
				} );
			}
			next();
		} );
	}

	/* ---------- Review Requests (rr*): screen, log, drawer block, send modal ---------- */

	var rr = cfg.reviews || {};
	var rrState = { page: 1, perPage: 50, status: 'all' };

	function rrScreen() {
		var tbody = $( 'stwp-rr-tbody' );
		if ( ! tbody ) {
			return;
		}
		var previewBtn = $( 'stwp-rr-preview-btn' );
		if ( previewBtn ) {
			previewBtn.addEventListener( 'click', rrMailPreview );
		}
		var modal = $( 'stwp-rr-mail-preview' );
		var closeModal = function () {
			if ( modal ) {
				modal.hidden = true;
				document.body.classList.remove( 'stwp-modal-open' );
			}
		};
		if ( modal ) {
			modal.addEventListener( 'click', function ( ev ) {
				if ( ev.target === modal ) {
					closeModal();
				}
			} );
			$( 'stwp-rr-mail-close' ).addEventListener( 'click', closeModal );
			document.addEventListener( 'keydown', function ( ev ) {
				if ( 'Escape' === ev.key ) {
					closeModal();
				}
			} );
		}
		var filter = $( 'stwp-rr-filter' );
		function setFilter( status ) {
			if ( filter ) {
				filter.querySelectorAll( '.stwp-chip' ).forEach( function ( c ) {
					c.classList.toggle( 'is-active', c.getAttribute( 'data-status' ) === status );
				} );
			}
			rrState.status = status || 'all';
			rrState.page = 1;
			rrLoadLog();
		}
		if ( filter ) {
			filter.querySelectorAll( '.stwp-chip' ).forEach( function ( chip ) {
				chip.addEventListener( 'click', function () {
					setFilter( chip.getAttribute( 'data-status' ) || 'all' );
				} );
			} );
		}
		document.querySelectorAll( '.stwp-rr-jump' ).forEach( function ( link ) {
			link.addEventListener( 'click', function ( ev ) {
				ev.preventDefault();
				setFilter( link.getAttribute( 'data-status' ) || 'all' );
				var card = $( 'stwp-rr-log' );
				if ( card && card.scrollIntoView ) {
					card.scrollIntoView( { behavior: 'smooth', block: 'start' } );
				}
			} );
		} );
		rrLoadLog();
	}

	// Render the email with whatever is in the subject / intro fields right now.
	function rrMailPreview() {
		var btn = $( 'stwp-rr-preview-btn' );
		var box = $( 'stwp-rr-mail-preview' );
		var host = $( 'stwp-rr-mail-body' );
		var subjectEl = $( 'stwp-rr-mail-subject' );
		var subject = $( 'stotoswp_rr_subject' );
		var heading = $( 'stotoswp_rr_heading' );
		var message = $( 'stotoswp_rr_message' );
		if ( ! box || ! host ) {
			return;
		}
		wbBusy( btn, true );
		wbFetch( rr.mailPreviewUrl, 'POST', {
			subject: subject ? subject.value : '',
			heading: heading ? heading.value : '',
			message: message ? message.value : ''
		} ).then( function ( r ) {
			wbBusy( btn, false );
			if ( ! r.ok ) {
				notice( wbMessage( r ), 'error' );
				return;
			}
			subjectEl.textContent = r.json.subject || '';
			// Same as the winback preview: server-built HTML from our own template,
			// parsed into inert nodes, links display-only.
			var doc = new window.DOMParser().parseFromString( r.json.html || '', 'text/html' );
			var wrapDoc = el( 'div', 'stwp-wb-mail-doc' );
			wrapDoc.setAttribute( 'style', doc.body.getAttribute( 'style' ) || '' );
			Array.prototype.slice.call( doc.body.childNodes ).forEach( function ( node ) {
				wrapDoc.appendChild( document.importNode( node, true ) );
			} );
			wrapDoc.querySelectorAll( 'script, style, iframe, object, embed, form' ).forEach( function ( node ) {
				node.parentNode.removeChild( node );
			} );
			wrapDoc.querySelectorAll( 'a' ).forEach( function ( a ) {
				a.removeAttribute( 'href' );
				a.setAttribute( 'role', 'link' );
			} );
			host.textContent = '';
			host.appendChild( wrapDoc );
			host.scrollTop = 0;
			box.hidden = false;
			document.body.classList.add( 'stwp-modal-open' );
		} ).catch( function () {
			wbBusy( btn, false );
			notice( i18n.loadError, 'error' );
		} );
	}

	function rrLoadLog() {
		var tbody = $( 'stwp-rr-tbody' );
		if ( ! tbody ) {
			return;
		}
		tbody.textContent = '';
		for ( var r = 0; r < 3; r++ ) {
			var tr = el( 'tr', 'is-skeleton' );
			for ( var c = 0; c < 7; c++ ) {
				var td = el( 'td' );
				td.appendChild( skel( 'stwp-skeleton-text stwp-skeleton-w76' ) );
				tr.appendChild( td );
			}
			tbody.appendChild( tr );
		}
		var url = rr.logUrl + '?page=' + rrState.page + '&per_page=' + rrState.perPage + '&status=' + encodeURIComponent( rrState.status );
		wbFetch( url ).then( function ( r ) {
			if ( ! r.ok ) {
				tbody.textContent = '';
				notice( wbMessage( r, i18n.rrLoadError ), 'error' );
				return;
			}
			rrRenderRows( r.json.rows || [] );
			rrRenderPager( r.json.total || 0, r.json.pages || 1 );
			rrRenderStats( r.json.stats || null );
		} ).catch( function () {
			tbody.textContent = '';
			notice( i18n.rrLoadError, 'error' );
		} );
	}

	function rrRenderStats( s ) {
		if ( ! s ) {
			return;
		}
		var rating = Number( s.avg_rating ) || 0;
		var map = { 'stwp-rr-stat-sent': fmtNum( s.sent ), 'stwp-rr-stat-reviewed': fmtNum( s.reviewed ), 'stwp-rr-stat-rate': ( Number( s.rate ) || 0 ).toFixed( 1 ) + '%', 'stwp-rr-stat-rating': rating > 0 ? '★ ' + rating.toFixed( 1 ) : '–' };
		Object.keys( map ).forEach( function ( id ) {
			var node = $( id );
			if ( node ) {
				node.textContent = map[ id ];
			}
		} );
	}

	function rrStatePill( state ) {
		var cls = 'reviewed' === state ? 'stwp-pill-healthy' : ( 'failed' === state ? 'stwp-pill-churned' : 'stwp-pill-sent' );
		var label = 'reviewed' === state ? i18n.rrStateReviewed : ( 'failed' === state ? i18n.rrStateFailed : i18n.rrStateSent );
		return el( 'span', 'stwp-pill ' + cls, label || state );
	}

	function rrRenderRows( rows ) {
		var tbody = $( 'stwp-rr-tbody' );
		tbody.textContent = '';
		if ( ! rows.length ) {
			var tr0 = el( 'tr' );
			var td0 = el( 'td', 'stwp-empty', i18n.rrEmpty );
			td0.colSpan = 7;
			tr0.appendChild( td0 );
			tbody.appendChild( tr0 );
			return;
		}
		rows.forEach( function ( row ) {
			var tr = el( 'tr' );
			var tdName = el( 'td' );
			tdName.appendChild( el( 'div', 'stwp-strong', row.name || row.email ) );
			tdName.appendChild( el( 'div', 'stwp-muted stwp-small', row.email ) );
			tr.appendChild( tdName );
			var tdOrder = el( 'td', 'stwp-tnum' );
			if ( row.order_id ) {
				var olink = el( 'a', 'stwp-detail-link', '#' + row.order_id );
				if ( row.order_url ) {
					olink.href = row.order_url;
					olink.target = '_blank';
					olink.rel = 'noopener';
				}
				tdOrder.appendChild( olink );
			} else {
				tdOrder.textContent = '–';
			}
			tr.appendChild( tdOrder );
			var names = ( row.products || [] ).map( function ( p ) { return p.name; } );
			tr.appendChild( el( 'td', null, names.join( ', ' ) ) );
			tr.appendChild( el( 'td', 'stwp-tnum', fmtDate( row.sent_at ) ) );
			var tdState = el( 'td' );
			tdState.appendChild( rrStatePill( row.state ) );
			if ( 'reviewed' === row.state ) {
				var line = el( 'div', 'stwp-small' );
				if ( row.review_rating > 0 ) {
					line.appendChild( el( 'span', 'stwp-tnum', '★ ' + row.review_rating + ' · ' ) );
				}
				var rlink = el( 'a', 'stwp-detail-link', i18n.rrViewReview || 'View review' );
				if ( row.review_url ) {
					rlink.href = row.review_url;
					rlink.target = '_blank';
					rlink.rel = 'noopener';
				}
				line.appendChild( rlink );
				tdState.appendChild( line );
				if ( row.reward && row.reward.code ) {
					tdState.appendChild( el( 'div', 'stwp-muted stwp-small', ( i18n.rrReward || 'Coupon sent: %s' ).replace( '%s', row.reward.code ) ) );
				}
			} else if ( 'failed' === row.state && row.error_message ) {
				tdState.appendChild( el( 'div', 'stwp-muted stwp-small', row.error_message ) );
			}
			tr.appendChild( tdState );
			tr.appendChild( el( 'td', 'stwp-muted', 'manual' === row.source ? i18n.wbSourceManual : i18n.wbSourceAuto ) );
			// Opt-out is shared with Winback: one pill, one confirmed action.
			var tdAct = el( 'td', 'stwp-wb-actions' );
			var statePill = el( 'span', 'stwp-pill' );
			var toggle = el( 'button', 'stwp-btn stwp-btn-secondary stwp-btn-sm' );
			toggle.type = 'button';
			var paint = function () {
				statePill.className = 'stwp-pill ' + ( row.excluded ? 'stwp-pill-prospect' : 'stwp-pill-healthy' );
				statePill.textContent = row.excluded ? i18n.wbExcludedPill : i18n.wbReceiving;
				toggle.textContent = row.excluded ? i18n.wbIncludeShort : i18n.wbExcludeShort;
				tr.classList.toggle( 'is-excluded', !! row.excluded );
			};
			paint();
			toggle.addEventListener( 'click', function ( ev ) {
				ev.stopPropagation();
				var excluding = ! row.excluded;
				popconfirm( toggle, {
					title: ( excluding ? i18n.wbExcludeTitle : i18n.wbIncludeTitle || '%s' ).replace( '%s', row.email ),
					text: excluding ? i18n.rrExcludeText : i18n.rrIncludeText,
					onConfirm: function () {
						wbOptout( row.email, excluding, function ( excluded ) {
							row.excluded = excluded;
							paint();
						} );
					}
				} );
			} );
			tdAct.appendChild( statePill );
			tdAct.appendChild( toggle );
			tr.appendChild( tdAct );
			tbody.appendChild( tr );
		} );
	}

	function rrRenderPager( total, pages ) {
		var pager = $( 'stwp-rr-pager' );
		if ( ! pager ) {
			return;
		}
		pager.textContent = '';
		if ( ! total ) {
			return;
		}
		var left = el( 'label', 'stwp-pager-size' );
		left.appendChild( el( 'span', 'stwp-pager-label', i18n.perPage || 'Rows per page' ) );
		var select = el( 'select', 'stwp-select stwp-select-sm' );
		PER_PAGE_OPTIONS.forEach( function ( n ) {
			var opt = el( 'option', null, n );
			opt.value = String( n );
			opt.selected = n === rrState.perPage;
			select.appendChild( opt );
		} );
		select.addEventListener( 'change', function () {
			rrState.perPage = parseInt( select.value, 10 ) || 50;
			rrState.page = 1;
			rrLoadLog();
		} );
		left.appendChild( select );
		pager.appendChild( left );

		var nav = el( 'div', 'stwp-pager-nav' );
		var prev = el( 'button', 'stwp-btn stwp-btn-secondary stwp-btn-sm', i18n.prev );
		prev.type = 'button';
		prev.disabled = rrState.page <= 1;
		prev.addEventListener( 'click', function () {
			rrState.page--;
			rrLoadLog();
		} );
		var next = el( 'button', 'stwp-btn stwp-btn-secondary stwp-btn-sm', i18n.next );
		next.type = 'button';
		next.disabled = rrState.page >= pages;
		next.addEventListener( 'click', function () {
			rrState.page++;
			rrLoadLog();
		} );
		nav.appendChild( prev );
		nav.appendChild( el( 'span', 'stwp-pager-label stwp-tnum', ( i18n.pageOf || '%1$s / %2$s' ).replace( '%1$s', rrState.page ).replace( '%2$s', pages ) ) );
		nav.appendChild( next );
		pager.appendChild( nav );
	}

	// Drawer block: request count, "Ask for a review" with the reason when it cannot be sent.
	function reviewsBlock( c, details ) {
		var block = el( 'div', 'stwp-drawer-block stwp-wb-drawer stwp-rr-drawer' );
		var body = el( 'div', 'stwp-wb-drawer-body' );
		body.detailsHost = details || null;
		body.appendChild( skel( 'stwp-skeleton-text stwp-skeleton-w180' ) );
		block.appendChild( body );
		if ( ! rr.customerUrl || ! c.id ) {
			body.textContent = '';
			return block;
		}
		rrLoadDrawer( c, body );
		return block;
	}

	function rrLoadDrawer( c, body ) {
		wbFetch( rr.customerUrl + '?customer=' + encodeURIComponent( c.id ) ).then( function ( r ) {
			body.textContent = '';
			if ( ! r.ok ) {
				body.appendChild( el( 'p', 'stwp-muted', wbMessage( r ) ) );
				return;
			}
			rrRenderDrawer( c, r.json, body );
		} ).catch( function () {
			body.textContent = '';
		} );
	}

	function rrBlockedText( state ) {
		var map = {
			cooldown: ( i18n.rrCooldown || '%s' ).replace( '%s', fmtDate( state.cooldown_until ) ),
			optout: i18n.rrExcluded,
			no_email: i18n.rrNoEmail,
			no_order: i18n.rrNoOrder,
			already_sent: i18n.rrAlreadySent,
			no_products: i18n.rrNoProducts,
			guest_blocked: i18n.rrGuestBlocked,
			reviews_off: i18n.rrReviewsOff,
			not_completed: i18n.rrNoOrder,
			failed_blocked: i18n.rrNoOrder
		};
		return map[ state.blocked_reason ] || i18n.rrNoOrder || '';
	}

	function rrRenderDrawer( c, state, body ) {
		body.textContent = '';
		var last = state.last;
		var countRow = el( 'div', 'stwp-detail-row stwp-rr-count-row' );
		countRow.appendChild( el( 'span', 'stwp-detail-label', i18n.rrCount || 'Review requests' ) );
		var countVal = el( 'span', 'stwp-detail-value stwp-tnum', fmtNum( state.sent_count || 0 ) );
		if ( last ) {
			countVal.appendChild( document.createTextNode( ' ' ) );
			countVal.appendChild( el( 'span', 'stwp-muted stwp-small', ( i18n.rrLastSent || '%s' ).replace( '%s', fmtAgo( last.sent_at ) ) ) );
		}
		countRow.appendChild( countVal );
		var host = body.detailsHost;
		if ( host ) {
			var old = host.querySelector( '.stwp-rr-count-row' );
			if ( old ) {
				host.removeChild( old );
			}
			host.appendChild( countRow );
		} else {
			body.appendChild( countRow );
		}
		if ( ! state.email ) {
			body.appendChild( el( 'p', 'stwp-muted', i18n.rrNoEmail ) );
			return;
		}
		var row = el( 'div', 'stwp-wb-drawer-actions' );
		var col = el( 'div', 'stwp-wb-send-col' );
		row.appendChild( col );
		var btn = el( 'button', 'stwp-btn stwp-btn-primary stwp-btn-sm' );
		btn.type = 'button';
		btn.appendChild( el( 'span', 'dashicons dashicons-star-filled' ) );
		btn.appendChild( el( 'span', null, i18n.rrSend ) );
		var tip = '';
		if ( state.blocked_reason || ! state.order ) {
			tip = rrBlockedText( state );
		}
		if ( tip ) {
			// A disabled button gets no mouse events, so the tooltip sits on a wrapper.
			btn.disabled = true;
			var wrapBtn = el( 'span' );
			wrapBtn.setAttribute( 'data-stwp-tip', tip );
			wrapBtn.appendChild( btn );
			col.appendChild( wrapBtn );
		} else {
			btn.addEventListener( 'click', function () {
				rrSendModal( c, state, body );
			} );
			col.appendChild( btn );
		}
		col.appendChild( freeLine() );
		if ( state.excluded ) {
			row.appendChild( el( 'span', 'stwp-muted stwp-small stwp-rr-excluded', i18n.rrExcluded || '' ) );
		}
		body.appendChild( row );
	}

	// Manual send: who, which order, which products, what it costs. One click, no fields.
	function rrSendModal( c, state, body ) {
		var order = state.order || {};
		var overlay = el( 'div', 'stwp-modal-overlay' );
		var modal = el( 'div', 'stwp-modal stwp-modal-form' );
		modal.setAttribute( 'role', 'dialog' );
		modal.setAttribute( 'aria-modal', 'true' );

		var head = el( 'div', 'stwp-modal-head' );
		head.appendChild( el( 'h2', 'stwp-modal-title', i18n.rrModalTitle || 'Ask for a review' ) );
		var close = el( 'button', 'stwp-drawer-close', '×' );
		close.type = 'button';
		close.setAttribute( 'aria-label', 'Close' );
		head.appendChild( close );
		modal.appendChild( head );

		var box = el( 'div', 'stwp-modal-body stwp-wb-form' );
		var card = el( 'div', 'stwp-wb-customer' );
		card.appendChild( el( 'div', 'stwp-avatar', ( c.name || c.email || '?' ).trim().charAt( 0 ).toUpperCase() ) );
		var who = el( 'div' );
		who.appendChild( el( 'div', 'stwp-strong', c.name || c.email ) );
		who.appendChild( el( 'div', 'stwp-muted stwp-small', c.email || state.email || '' ) );
		card.appendChild( who );
		box.appendChild( card );

		var costP = el( 'p', 'stwp-wb-cost' );
		costP.appendChild( freeLine() );
		box.appendChild( costP );

		box.appendChild( el( 'p', 'stwp-strong stwp-rr-order', ( i18n.rrOrderLine || 'Order #%1$s, completed %2$s' ).replace( '%1$s', order.number || order.id ).replace( '%2$s', fmtDate( order.completed_at ) ) ) );
		box.appendChild( el( 'p', 'stwp-muted stwp-small', i18n.rrProducts || '' ) );
		var list = el( 'ul', 'stwp-rr-products' );
		( order.products || [] ).forEach( function ( p ) {
			var li = el( 'li', 'stwp-rr-product' );
			var thumb = el( 'span', 'stwp-rr-thumb' );
			if ( p.image ) {
				var img = el( 'img' );
				img.src = p.image;
				img.alt = '';
				img.width = 40;
				img.height = 40;
				thumb.appendChild( img );
			}
			li.appendChild( thumb );
			li.appendChild( el( 'span', 'stwp-rr-product-name', p.name ) );
			list.appendChild( li );
		} );
		box.appendChild( list );
		modal.appendChild( box );

		var foot = el( 'div', 'stwp-modal-foot' );
		var errorBox = el( 'p', 'stwp-modal-error' );
		errorBox.hidden = true;
		foot.appendChild( errorBox );
		var cancel = el( 'button', 'stwp-btn stwp-btn-secondary', i18n.wbCancel || 'Cancel' );
		cancel.type = 'button';
		var sendLabel = i18n.rrSendBtn || 'Send request';
		var send = el( 'button', 'stwp-btn stwp-btn-primary', sendLabel );
		send.type = 'button';
		foot.appendChild( cancel );
		foot.appendChild( send );
		modal.appendChild( foot );
		overlay.appendChild( modal );
		document.body.appendChild( overlay );
		document.body.classList.add( 'stwp-modal-open' );
		send.focus();

		var sending = false;
		function closeModal() {
			if ( sending ) {
				return;
			}
			if ( overlay.parentNode ) {
				overlay.parentNode.removeChild( overlay );
			}
			if ( ! document.querySelector( '.stwp-modal-overlay' ) ) {
				document.body.classList.remove( 'stwp-modal-open' );
			}
			document.removeEventListener( 'keydown', onKey );
		}
		function onKey( ev ) {
			if ( 'Escape' === ev.key && overlay === document.querySelector( '.stwp-modal-overlay:last-of-type' ) ) {
				closeModal();
			}
		}
		document.addEventListener( 'keydown', onKey );
		close.addEventListener( 'click', closeModal );
		cancel.addEventListener( 'click', closeModal );
		overlay.addEventListener( 'click', function ( ev ) {
			if ( ev.target === overlay ) {
				closeModal();
			}
		} );

		send.addEventListener( 'click', function () {
			if ( sending ) {
				return;
			}
			sending = true;
			errorBox.hidden = true;
			wbBusy( send, true, i18n.rrSending );
			wbFetch( rr.sendUrl, 'POST', { customer: c.id, order_id: order.id || 0 } ).then( function ( r ) {
				sending = false;
				if ( ! r.ok ) {
					wbBusy( send, false, sendLabel );
					errorBox.textContent = wbMessage( r );
					errorBox.hidden = false;
					return;
				}
				closeModal();
				notice( ( i18n.rrSentNotice || '%s' ).replace( '%s', c.name || c.email || state.email ), 'success' );
				body.textContent = '';
				body.appendChild( skel( 'stwp-skeleton-text stwp-skeleton-w180' ) );
				rrLoadDrawer( c, body );
			} ).catch( function () {
				sending = false;
				wbBusy( send, false, sendLabel );
				notice( i18n.loadError, 'error' );
			} );
		} );
	}

	// Drawer block: last coupon, "Send winback coupon", exclude checkbox.
	function winbackBlock( c, details ) {
		var block = el( 'div', 'stwp-drawer-block stwp-wb-drawer' );
		var body = el( 'div', 'stwp-wb-drawer-body' );
		body.detailsHost = details || null;
		body.appendChild( skel( 'stwp-skeleton-text stwp-skeleton-w180' ) );
		block.appendChild( body );
		if ( ! wb.customerUrl || ! c.id ) {
			body.textContent = '';
			return block;
		}
		wbFetch( wb.customerUrl + '?customer=' + encodeURIComponent( c.id ) ).then( function ( r ) {
			body.textContent = '';
			if ( ! r.ok ) {
				body.appendChild( el( 'p', 'stwp-muted', wbMessage( r ) ) );
				return;
			}
			wbRenderDrawer( c, r.json, body );
		} ).catch( function () {
			body.textContent = '';
		} );
		return block;
	}

	function wbRenderDrawer( c, state, body ) {
		body.textContent = '';
		var last = state.last;
		// Same shape as the detail rows above: label on the left, number on the right.
		var countRow = el( 'div', 'stwp-detail-row stwp-wb-count-row' );
		countRow.appendChild( el( 'span', 'stwp-detail-label', i18n.wbCount || 'Winback coupons' ) );
		var countVal = el( 'span', 'stwp-detail-value stwp-tnum', fmtNum( state.sent_count || 0 ) );
		if ( last ) {
			countVal.appendChild( document.createTextNode( ' ' ) );
			countVal.appendChild( el( 'span', 'stwp-muted stwp-small', ( i18n.wbLastSent || '%s' ).replace( '%s', fmtAgo( last.issued_at ) ) ) );
		}
		countRow.appendChild( countVal );
		var host = body.detailsHost;
		if ( host ) {
			var old = host.querySelector( '.stwp-wb-count-row' );
			if ( old ) {
				host.removeChild( old );
			}
			host.appendChild( countRow ); // right after Last Order
		} else {
			body.appendChild( countRow );
		}
		if ( ! state.email ) {
			body.appendChild( el( 'p', 'stwp-muted', i18n.wbNoEmail ) );
			return;
		}
		// One row: the send button on the left, the exclude switch on the right.
		var row = el( 'div', 'stwp-wb-drawer-actions' );
		var col = el( 'div', 'stwp-wb-send-col' );
		row.appendChild( col );
		var btn = el( 'button', 'stwp-btn stwp-btn-primary stwp-btn-sm' );
		btn.type = 'button';
		btn.appendChild( el( 'span', 'dashicons dashicons-tickets-alt' ) );
		btn.appendChild( el( 'span', null, i18n.wbSend ) );
		if ( state.in_cooldown ) {
			btn.disabled = true;
			var wrapBtn = el( 'span' );
			wrapBtn.setAttribute( 'data-stwp-tip', ( i18n.wbCooldown || '%s' ).replace( '%s', fmtDate( state.cooldown_until ) ) );
			wrapBtn.appendChild( btn );
			col.appendChild( wrapBtn );
		} else if ( state.excluded ) {
			btn.disabled = true;
			col.appendChild( btn );
		} else {
			btn.addEventListener( 'click', function () {
				wbSendModal( c, state, body );
			} );
			col.appendChild( btn );
		}
		col.appendChild( freeLine() );
		var label = el( 'label', 'stwp-check stwp-switch-inline stwp-wb-exclude' );
		var box = el( 'input', 'stwp-toggle-input' );
		box.type = 'checkbox';
		box.checked = !! state.excluded;
		label.appendChild( box );
		label.appendChild( el( 'span', 'stwp-toggle stwp-toggle-sm' ) );
		label.appendChild( el( 'span', null, i18n.wbExclude ) );
		box.addEventListener( 'change', function () {
			box.disabled = true;
			wbOptout( state.email, box.checked, function ( excluded ) {
				box.disabled = false;
				box.checked = excluded;
				state.excluded = excluded;
				wbRenderDrawer( c, state, body );
			} );
		} );
		row.appendChild( label );
		body.appendChild( row );
	}

	function init() {
		flashNotices();

		// Every classic form (admin-post) shows that it is working: fields dimmed,
		// buttons disabled, spinner on the button that was pressed. Forms handled
		// in JS call preventDefault() first and are left alone.
		document.addEventListener( 'submit', function ( ev ) {
			var form = ev.target;
			if ( ev.defaultPrevented || ! form || ! form.closest || ! form.closest( '.stwp-wrap, .stwp-modal-overlay, .stwp-pop' ) ) {
				return;
			}
			var action = form.getAttribute( 'action' ) || '';
			if ( action && action.indexOf( 'admin-post.php' ) === -1 ) {
				return;
			}
			var btn = ev.submitter || form.querySelector( 'button[type="submit"], input[type="submit"]' );
			window.setTimeout( function () {
				// After the browser has collected the values: disabled fields would not be submitted.
				form.classList.add( 'is-busy' );
				form.querySelectorAll( 'input, select, textarea' ).forEach( function ( n ) {
					if ( 'hidden' !== n.type ) {
						n.readOnly = true;
					}
				} );
				form.querySelectorAll( 'button' ).forEach( function ( b ) {
					b.disabled = true;
				} );
				if ( btn ) {
					btn.classList.add( 'is-busy' );
				}
			}, 0 );
		} );
		// Back button from the next page (bfcache): the form must not stay frozen.
		window.addEventListener( 'pageshow', function ( ev ) {
			if ( ! ev.persisted ) {
				return;
			}
			document.querySelectorAll( 'form.is-busy' ).forEach( function ( form ) {
				form.classList.remove( 'is-busy' );
				form.querySelectorAll( 'input, select, textarea' ).forEach( function ( n ) { n.readOnly = false; } );
				form.querySelectorAll( 'button' ).forEach( function ( b ) { b.disabled = false; b.classList.remove( 'is-busy' ); } );
			} );
		} );

		// Settings: the day inputs belong to "Set manually" only.
		var modeRadios = document.querySelectorAll( 'input[name="stotoswp_thresholds_mode"]' );
		var daysBox = $( 'stwp-threshold-days' );
		if ( modeRadios.length && daysBox ) {
			modeRadios.forEach( function ( r ) {
				r.addEventListener( 'change', function () {
					var manual = document.querySelector( 'input[name="stotoswp_thresholds_mode"]:checked' );
					daysBox.hidden = ! ( manual && 'manual' === manual.value );
				} );
			} );
		}

		// "Sent via Stotos" switch (Settings): tint follows the checkbox until Save.
		var brandingToggle = $( 'stwp-branding-toggle' );
		if ( brandingToggle ) {
			brandingToggle.addEventListener( 'change', function () {
				var row = brandingToggle.closest( '.stwp-wb-switch' );
				if ( row ) {
					row.classList.toggle( 'is-on', brandingToggle.checked );
				}
			} );
		}

		// "Cancel" inside a <details> confirmation: close it.
		document.addEventListener( 'click', function ( ev ) {
			var cancel = ev.target.closest ? ev.target.closest( '.stwp-confirm-cancel' ) : null;
			if ( cancel ) {
				ev.preventDefault();
				var box = cancel.closest( 'details' );
				if ( box ) {
					box.open = false;
				}
			}
		} );

		if ( ! wrap ) {
			return;
		}

		document.querySelectorAll( '.stwp-range-btn' ).forEach( function ( btn ) {
			var btnPeriod = btn.getAttribute( 'data-period' );
			btn.classList.toggle( 'is-active', btnPeriod === state.period );
			btn.addEventListener( 'click', function () {
				document.querySelectorAll( '.stwp-range-btn' ).forEach( function ( b ) {
					b.classList.remove( 'is-active' );
				} );
				btn.classList.add( 'is-active' );
				state.period = PERIODS.indexOf( btnPeriod ) !== -1 ? btnPeriod : '30d';
				fetchData( false );
				syncUrl();
			} );
		} );

		var refresh = $( 'stwp-refresh' );
		if ( refresh ) {
			refresh.addEventListener( 'click', function () {
				fetchData( true );
			} );
		}

		var searchTimer = null;
		var search = $( 'stwp-search' );
		if ( search ) {
			search.addEventListener( 'input', function ( ev ) {
				window.clearTimeout( searchTimer );
				searchTimer = window.setTimeout( function () {
					state.search = ev.target.value || '';
					state.page = 1;
					renderTable();
				}, 200 );
			} );
		}


		var overlay = $( 'stwp-drawer-overlay' );
		if ( overlay ) {
			overlay.addEventListener( 'click', closeDrawer );
		}
		document.addEventListener( 'keydown', function ( ev ) {
			if ( 'Escape' === ev.key ) {
				closeDrawer();
			}
		} );

		if ( 'winback' === view ) {
			wbScreen();
		}
		if ( 'reviews' === view ) {
			rrScreen();
		}

		// Screens with KPI / table components need the loyalty payload.
		var needsData = $( 'stwp-kpis' ) || $( 'stwp-tbody' );
		if ( ! needsData ) {
			return;
		}
		if ( cfg.wcActive ) {
			fetchData( false );
		} else if ( $( 'stwp-kpis' ) || $( 'stwp-tbody' ) ) {
			notice( i18n.loadError || 'WooCommerce is not active.', 'error' );
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
