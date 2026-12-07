/**
 * Shader backgrounds for the pay page and the checkout scene (four of them, drawn by the GPU in one small canvas),
 * and the moving light on the liquid glass card. Nothing runs while the background is off screen, the tab is hidden
 * or the checkout is closed; a payer who asks for less motion gets one still frame; no WebGL leaves the CSS gradient.
 */
( function () {
	'use strict';

	const VERT = 'attribute vec2 p;void main(){gl_Position=vec4(p,0.,1.);}';

	const HEAD = [
		'#ifdef GL_FRAGMENT_PRECISION_HIGH',
		'precision highp float;',
		'#else',
		'precision mediump float;',
		'#endif',
		'uniform vec2 r;uniform float t;uniform vec3 bg;uniform vec3 ca;uniform vec3 cb;',
		'float h(vec2 p){return fract(sin(dot(p,vec2(127.1,311.7)))*43758.5453);}',
		'float n(vec2 p){vec2 i=floor(p),f=fract(p);f=f*f*(3.-2.*f);return mix(mix(h(i),h(i+vec2(1.,0.)),f.x),mix(h(i+vec2(0.,1.)),h(i+vec2(1.,1.)),f.x),f.y);}',
		'float fbm(vec2 p){float v=0.,a=.5;for(int i=0;i<4;i++){v+=a*n(p);p=p*2.02+vec2(1.7,9.2);a*=.5;}return v;}',
		'vec2 uv(){vec2 q=gl_FragCoord.xy/r;q.x*=r.x/r.y;return q;}',
		'void done(vec3 c){c+=(h(gl_FragCoord.xy)-.5)/255.;gl_FragColor=vec4(c,1.);}'
	].join( '\n' );

	// Each body is the whole look of one background. They only blend towards the two colours, never add light, so
	// they read the same on a pale page and on a dark one.
	const BODIES = {
		// Ribbons of light that sway across the page.
		aurora: [
			'void main(){vec2 q=uv();float y=gl_FragCoord.y/r.y;vec3 c=bg;',
			'for(int i=0;i<3;i++){float k=float(i);',
			'float cy=.3+.2*k+(fbm(vec2(q.x*1.1+k*3.1,t*.07+k))-.5)*.55;',
			'float d=y-cy;float s=exp(-d*d*26.)*(.45+.75*fbm(vec2(q.x*2.6+k*1.7,t*.12+k*2.)));',
			'c=mix(c,mix(ca,cb,clamp(k*.5+q.x*.25,0.,1.)),clamp(s,0.,1.)*.62);}',
			'done(c);}'
		].join( '' ),
		// Folds of cloth, warped by a few sines, with a soft sheen along the ridges.
		silk: [
			'void main(){vec2 p=uv()*1.5;',
			'for(int i=1;i<5;i++){float k=float(i);p.x+=.45/k*sin(k*p.y*1.7+t*.16+k);p.y+=.45/k*cos(k*p.x*1.3-t*.13+k*1.7);}',
			'float v=.5+.5*sin(p.x*2.2+p.y*1.6);',
			'vec3 c=mix(bg,mix(ca,cb,.5+.5*sin(p.x+p.y)),smoothstep(0.,1.,v)*.6);',
			'c=mix(c,vec3(1.),pow(v,7.)*.16);done(c);}'
		].join( '' ),
		// Soft blobs that melt into each other, like a lava lamp.
		plasma: [
			'void main(){vec2 q=uv();float a=r.x/r.y;float f=0.;',
			'for(int i=0;i<5;i++){float k=float(i);',
			'vec2 c=vec2(a*.5+.55*a*sin(t*.11+k*1.9+k*k*.3),.5+.36*cos(t*.09+k*2.3));',
			'vec2 d=q-c;f+=.03/(dot(d,d)+.0006);}',
			'float m=smoothstep(.8,1.25,f);float g=smoothstep(.15,.8,f)*.3;',
			'vec3 blob=mix(ca,cb,clamp(q.y+.15*sin(t*.2+q.x*3.),0.,1.));',
			'done(mix(mix(bg,blob,g),blob,m*.85));}'
		].join( '' ),
		// Slow clouds of colour, folded into themselves.
		nebula: [
			'void main(){vec2 q=uv()*1.6;',
			'vec2 w=vec2(fbm(q+t*.03),fbm(q+vec2(5.2,1.3)-t*.025));',
			'float f=fbm(q+3.*w+t*.02);',
			'vec3 c=mix(bg,ca,smoothstep(.25,.75,f)*.82);',
			'c=mix(c,cb,smoothstep(.45,.95,fbm(q*1.3+4.*w+7.))*.62);',
			'done(c);}'
		].join( '' )
	};

	const FRAME_MS = 1000 / 30;
	const SCALE = 0.5;
	const MAX_W = 960;
	const reduce = window.matchMedia ? window.matchMedia( '(prefers-reduced-motion: reduce)' ) : { matches: false };
	const swatch = document.createElement( 'canvas' ).getContext( '2d', { willReadFrequently: true } );
	const live = new Set();
	let rafId = 0;

	// Any CSS colour as 0 to 1 triples.
	function colour( value, fallback ) {
		if ( ! swatch || ! value ) {
			return fallback;
		}

		swatch.clearRect( 0, 0, 1, 1 );
		swatch.fillStyle = '#000';
		swatch.fillStyle = value.trim();
		swatch.fillRect( 0, 0, 1, 1 );

		const px = swatch.getImageData( 0, 0, 1, 1 ).data;

		return [ px[ 0 ] / 255, px[ 1 ] / 255, px[ 2 ] / 255 ];
	}

	function shaderOf( host ) {
		const found = /iftp-btn-pageshader--([a-z]+)/.exec( host.className || '' );

		return found && BODIES[ found[ 1 ] ] ? found[ 1 ] : 'aurora';
	}

	// Only the pay page, a checkout scene and the editor's big preview; the little look swatches just show the glow.
	function wanted( host ) {
		return host.classList.contains( 'iftp-btn-pagebg--shader' ) && ( host === document.body || host.matches( '.iftp-btn-sheet--scene, .iftp-btn-look-preview__pagebg' ) );
	}

	function build( gl, name ) {
		const make = function ( type, source ) {
			const shader = gl.createShader( type );

			gl.shaderSource( shader, source );
			gl.compileShader( shader );

			return gl.getShaderParameter( shader, gl.COMPILE_STATUS ) ? shader : null;
		};
		const vs = make( gl.VERTEX_SHADER, VERT );
		const fs = make( gl.FRAGMENT_SHADER, HEAD + '\n' + BODIES[ name ] );

		if ( ! vs || ! fs ) {
			return null;
		}

		const program = gl.createProgram();

		gl.attachShader( program, vs );
		gl.attachShader( program, fs );
		gl.linkProgram( program );

		if ( ! gl.getProgramParameter( program, gl.LINK_STATUS ) ) {
			return null;
		}

		return {
			program: program,
			r: gl.getUniformLocation( program, 'r' ),
			t: gl.getUniformLocation( program, 't' ),
			bg: gl.getUniformLocation( program, 'bg' ),
			ca: gl.getUniformLocation( program, 'ca' ),
			cb: gl.getUniformLocation( program, 'cb' ),
			p: gl.getAttribLocation( program, 'p' )
		};
	}

	function mount( host ) {
		if ( host.__iftpShader ) {
			host.__iftpShader.refresh();

			return;
		}

		if ( ! wanted( host ) ) {
			return;
		}

		const canvas = document.createElement( 'canvas' );

		canvas.className = 'iftp-btn-shader';
		canvas.setAttribute( 'aria-hidden', 'true' );

		const gl = canvas.getContext( 'webgl', { alpha: false, antialias: false, depth: false, stencil: false, powerPreference: 'low-power' } );

		if ( ! gl ) {
			return;
		}

		host.insertBefore( canvas, host.firstChild );

		const buffer = gl.createBuffer();

		gl.bindBuffer( gl.ARRAY_BUFFER, buffer );
		gl.bufferData( gl.ARRAY_BUFFER, new Float32Array( [ -1, -1, 3, -1, -1, 3 ] ), gl.STATIC_DRAW );

		const state = { name: '', prog: null, bg: [ 0.94, 0.95, 0.97 ], ca: [ 0, 0.38, 0.61 ], cb: [ 0, 0.65, 0.89 ], visible: false, last: 0, start: performance.now(), lost: false };

		const size = function () {
			const w = Math.max( 2, Math.min( MAX_W, Math.round( canvas.clientWidth * SCALE ) ) );
			const h = Math.max( 2, Math.round( w * ( canvas.clientHeight / Math.max( 1, canvas.clientWidth ) ) ) );

			if ( canvas.width !== w || canvas.height !== h ) {
				canvas.width = w;
				canvas.height = h;
			}
		};

		const draw = function ( now ) {
			if ( ! state.prog || state.lost ) {
				return;
			}

			size();
			gl.viewport( 0, 0, canvas.width, canvas.height );
			gl.useProgram( state.prog.program );
			gl.bindBuffer( gl.ARRAY_BUFFER, buffer );
			gl.enableVertexAttribArray( state.prog.p );
			gl.vertexAttribPointer( state.prog.p, 2, gl.FLOAT, false, 0, 0 );
			gl.uniform2f( state.prog.r, canvas.width, canvas.height );
			gl.uniform1f( state.prog.t, reduce.matches ? 14 : ( now - state.start ) / 1000 + 14 );
			gl.uniform3fv( state.prog.bg, state.bg );
			gl.uniform3fv( state.prog.ca, state.ca );
			gl.uniform3fv( state.prog.cb, state.cb );
			gl.drawArrays( gl.TRIANGLES, 0, 3 );
		};

		const api = {
			canvas: canvas,
			// Reads the page's colours and shader again: a look changed, or the dark mode switched.
			refresh: function () {
				if ( ! wanted( host ) ) {
					canvas.hidden = true;
					state.visible = false;
					live.delete( api );

					return;
				}

				canvas.hidden = false;

				const style = window.getComputedStyle( host );
				const name = shaderOf( host );

				state.bg = colour( style.getPropertyValue( '--iftp-page-bg' ), state.bg );
				state.ca = colour( style.getPropertyValue( '--iftp-brand' ), state.ca );
				state.cb = colour( style.getPropertyValue( '--iftp-second' ), state.cb );

				if ( name !== state.name ) {
					state.name = name;
					state.prog = build( gl, name );
				}

				if ( ! state.prog ) {
					canvas.hidden = true;

					return;
				}

				if ( state.visible ) {
					live.add( api );
				}

				draw( performance.now() );
				kick();
			},
			frame: function ( now ) {
				if ( now - state.last < FRAME_MS ) {
					return;
				}

				state.last = now;
				draw( now );
			}
		};

		const watch = new IntersectionObserver( function ( entries ) {
			state.visible = entries[ entries.length - 1 ].isIntersecting;

			if ( state.visible && ! canvas.hidden ) {
				live.add( api );
				// Back on screen: one frame right away, so it never shows a stale one.
				draw( performance.now() );
				kick();
			} else {
				live.delete( api );
			}
		} );

		canvas.addEventListener( 'webglcontextlost', function ( event ) {
			event.preventDefault();
			state.lost = true;
			canvas.hidden = true;
			live.delete( api );
		} );

		canvas.addEventListener( 'webglcontextrestored', function () {
			state.lost = false;
			state.name = '';
			api.refresh();
		} );

		if ( window.ResizeObserver ) {
			new ResizeObserver( function () {
				if ( state.visible ) {
					draw( performance.now() );
				}
			} ).observe( canvas );
		}

		host.__iftpShader = api;
		watch.observe( host );
		api.refresh();
	}

	function tick( now ) {
		rafId = 0;

		if ( reduce.matches || document.hidden || ! live.size ) {
			return;
		}

		live.forEach( function ( api ) {
			api.frame( now );
		} );
		rafId = window.requestAnimationFrame( tick );
	}

	function kick() {
		if ( ! rafId && ! reduce.matches && live.size && ! document.hidden ) {
			rafId = window.requestAnimationFrame( tick );
		}
	}

	document.addEventListener( 'visibilitychange', kick );

	// The liquid glass card: a light that follows the pointer across it. Only cards that asked for it are touched.
	let pointer = null;
	let queued = false;

	function glassTarget( root ) {
		if ( root.matches( '.iftp-btn-sheet:not(.iftp-btn-sheet--scene)' ) ) {
			return root;
		}

		return root.querySelector( ':scope > .iftp-btn-form' ) || root.querySelector( '.iftp-btn-form' );
	}

	function glint() {
		queued = false;

		if ( ! pointer ) {
			return;
		}

		document.querySelectorAll( '.iftp-btn-card--liquid' ).forEach( function ( root ) {
			const card = glassTarget( root );

			if ( ! card ) {
				return;
			}

			const box = card.getBoundingClientRect();

			if ( ! box.width ) {
				return;
			}

			const x = Math.max( -20, Math.min( 120, ( ( pointer.x - box.left ) / box.width ) * 100 ) );
			const y = Math.max( -20, Math.min( 120, ( ( pointer.y - box.top ) / box.height ) * 100 ) );

			card.style.setProperty( '--iftp-gx', Math.round( x ) + '%' );
			card.style.setProperty( '--iftp-gy', Math.round( y ) + '%' );
		} );
	}

	function listen() {
		if ( reduce.matches || ! window.matchMedia( '(hover: hover)' ).matches ) {
			return;
		}

		document.addEventListener( 'pointermove', function ( event ) {
			pointer = { x: event.clientX, y: event.clientY };

			if ( ! queued ) {
				queued = true;
				window.requestAnimationFrame( glint );
			}
		}, { passive: true } );
	}

	// A shader host gets its canvas (and its WebGL context) only once it is on screen, so a page with many buttons
	// doesn't hold a context for every closed checkout.
	function arm( host ) {
		if ( host.__iftpShader ) {
			host.__iftpShader.refresh();

			return;
		}

		if ( host.__iftpArm || ! wanted( host ) ) {
			return;
		}

		host.__iftpArm = new IntersectionObserver( function ( entries, observer ) {
			if ( entries.some( function ( entry ) {
				return entry.isIntersecting;
			} ) ) {
				observer.disconnect();
				host.__iftpArm = null;
				mount( host );
			}
		} );
		host.__iftpArm.observe( host );
	}

	// Arms (or refreshes) every shader background under root; callers use it after they change a look's classes.
	function scan( root ) {
		const base = root || document;

		if ( base.classList ) {
			arm( base );
		}

		base.querySelectorAll( '.iftp-btn-pagebg--shader' ).forEach( arm );

		// A host that stopped being a shader one hides its canvas.
		base.querySelectorAll( '[class*="iftp-btn-pagebg--"]:not(.iftp-btn-pagebg--shader)' ).forEach( function ( host ) {
			if ( host.__iftpShader ) {
				host.__iftpShader.refresh();
			}
		} );
	}

	window.iftpBtnShader = { scan: scan };

	function boot() {
		scan( document );
		listen();
		followScheme();
	}

	// The colours the shader draws with come from the page's CSS, and Light, Dark or System changes them after the canvas
	// has read them once. So when the mode switches I read them again, a frame later, once the new styles have applied.
	function followScheme() {
		const again = function () {
			window.requestAnimationFrame( function () {
				window.requestAnimationFrame( function () {
					live.forEach( function ( api ) {
						api.refresh();
					} );
				} );
			} );
		};

		new MutationObserver( again ).observe( document.documentElement, { attributes: true, attributeFilter: [ 'data-iftp-scheme' ] } );

		if ( window.matchMedia ) {
			window.matchMedia( '(prefers-color-scheme: dark)' ).addEventListener( 'change', again );
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
}() );
