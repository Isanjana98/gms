/*
 * The public website's behaviour and motion.
 *
 * Three animation libraries are loaded ahead of this file by the layout, each
 * given the work it is genuinely best at rather than all three doing a little
 * of everything:
 *
 *   GSAP + ScrollTrigger  Anything tied to scroll position: the section
 *                         reveals, the hero parallax, the sticky header and
 *                         the marquee's reaction to scroll velocity.
 *
 *   anime.js              Numbers and staggers: the hero counters, and the
 *                         gallery's grid-ordered entrance, which anime's
 *                         grid stagger expresses in one line.
 *
 *   Motion                Springs on things a visitor touches: the lightbox
 *                         and the buttons. This is the same library as
 *                         "Motion for React", loaded through its vanilla DOM
 *                         entry point — this site is server-rendered Blade
 *                         and has no React in it, so the React bindings
 *                         would have nothing to bind to.
 *
 * Everything here is still an enhancement, and that has not been given up to
 * get it. Each feature looks for its library and falls back to the plain
 * implementation when it is missing, so a blocked or failed script leaves a
 * working site rather than a broken one. `prefers-reduced-motion` turns all
 * of it off rather than down — the libraries load and are simply not used.
 *
 * Ownership is the thing to keep straight when editing this file. Where a
 * library drives an element, it owns that element's `transform` and `opacity`
 * outright and site.css stands its own transition down; two easings on one
 * property is how these effects start to feel cheap. An element a library has
 * claimed is marked `data-reveal-owner`, which is what the stylesheet keys on.
 */
(function () {
  'use strict'

  /* ------------------------------------------------------------ libraries */

  var reduced = window.matchMedia('(prefers-reduced-motion: reduce)')

  /*
   * One decision, read once. Nothing below animates when this is false: the
   * reveals resolve to "visible", the counters to their final figure, the
   * marquee to the stylesheet's own handling.
   */
  var motionOk = !reduced.matches

  var gsap = window.gsap
  var ScrollTrigger = window.ScrollTrigger
  var anime = window.anime
  var Motion = window.Motion

  var useGsap = motionOk && !!gsap && !!ScrollTrigger
  var useAnime = motionOk && !!anime && typeof anime.animate === 'function'
  var useMotion = motionOk && !!Motion && typeof Motion.animate === 'function'

  var root = document.documentElement

  if (useGsap) {
    // ScrollTrigger self-registers when loaded from a script tag, but saying
    // so explicitly costs nothing and survives a change of build.
    gsap.registerPlugin(ScrollTrigger)
    gsap.defaults({ ease: 'power3.out', duration: 0.85 })
  }

  // Read by site.css to drop the CSS transitions these two now drive.
  if (useGsap) root.classList.add('js-gsap')
  if (useMotion) root.classList.add('js-motion')

  /* -------------------------------------------------------------- helpers */

  function $(selector, context) {
    return Array.prototype.slice.call((context || document).querySelectorAll(selector))
  }

  function clamp(value, min, max) {
    return Math.min(Math.max(value, min), max)
  }

  /**
   * Mark an element as driven by a library, so the stylesheet stops
   * transitioning the properties that library is about to write every frame.
   */
  function claim(elements, owner) {
    elements.forEach(function (el) { el.setAttribute('data-reveal-owner', owner) })
    return elements
  }

  function isClaimed(el) {
    return el.hasAttribute('data-reveal-owner')
  }

  /** Reveal with no animation at all — reduced motion, or no library. */
  function showNow(elements) {
    elements.forEach(function (el) { el.classList.add('is-in') })
  }

  /**
   * Is any part of this element within the viewport right now?
   *
   * Deliberately the whole viewport and not some comfortable fraction of it.
   * The hero statistics land a few pixels above the fold on a laptop — which
   * is where a designer puts them — and anything stricter decides they are
   * off screen and leaves them reading zero.
   */
  function onScreen(el) {
    var rect = el.getBoundingClientRect()
    var height = window.innerHeight || root.clientHeight

    return rect.bottom > 0 && rect.top < height && rect.width > 0
  }

  /**
   * Run `fn(el)` the first time `el` is on screen, once only.
   *
   * ScrollTrigger where it is available so there is a single scroll listener
   * for the whole page rather than one observer per feature; otherwise an
   * IntersectionObserver; otherwise immediately, which is the right answer
   * for a browser old enough to have neither.
   */
  function whenInView(el, fn) {
    /*
     * Already on screen when the page loads.
     *
     * Both mechanisms below key on an element *crossing* into view, and
     * something above the fold never crosses anything. The hero counters are
     * the case that matters: without this they sit at zero until the visitor
     * scrolls past them and back again, which most never do.
     */
    if (onScreen(el)) {
      fn(el)

      return
    }

    if (useGsap) {
      ScrollTrigger.create({
        trigger: el,
        start: 'top 85%',
        once: true,
        onEnter: function () { fn(el) },
      })

      return
    }

    if (!('IntersectionObserver' in window)) {
      fn(el)

      return
    }

    var observer = new IntersectionObserver(
      function (entries) {
        entries.forEach(function (entry) {
          if (!entry.isIntersecting) return
          observer.unobserve(entry.target)
          fn(entry.target)
        })
      },
      { threshold: 0.35, rootMargin: '0px 0px -8% 0px' },
    )

    observer.observe(el)
  }

  /**
   * The starting state for a reveal, matching what site.css would have done.
   *
   * @return {object} GSAP/Motion properties
   */
  function hiddenState(el) {
    var variant = el.getAttribute('data-reveal')

    if (variant === 'left') return { opacity: 0, x: -24, y: 0, scale: 1 }
    if (variant === 'scale') return { opacity: 0, x: 0, y: 0, scale: 0.94 }

    return { opacity: 0, x: 0, y: 22, scale: 1 }
  }

  /**
   * Wrap every word in its own inline-block span, leaving the surrounding
   * markup intact.
   *
   * The headline is author-controlled HTML — it carries `<br>` and the `<em>`
   * that colours the accent word — so this walks text nodes rather than
   * touching innerHTML, which would throw the elements away. Whitespace is
   * kept as its own text node: with the words turned into inline-blocks,
   * dropping it would run them together.
   *
   * @return {Element[]} the word spans, in reading order
   */
  function splitWords(container) {
    var walker = document.createTreeWalker(container, NodeFilter.SHOW_TEXT, null)
    var textNodes = []
    var words = []
    var node

    while ((node = walker.nextNode())) textNodes.push(node)

    textNodes.forEach(function (textNode) {
      var text = textNode.nodeValue

      if (!text || !text.trim()) return

      var fragment = document.createDocumentFragment()

      text.split(/(\s+)/).forEach(function (chunk) {
        if (chunk === '') return

        if (/^\s+$/.test(chunk)) {
          fragment.appendChild(document.createTextNode(chunk))

          return
        }

        var span = document.createElement('span')
        span.className = 'word'
        span.textContent = chunk
        fragment.appendChild(span)
        words.push(span)
      })

      textNode.parentNode.replaceChild(fragment, textNode)
    })

    return words
  }

  /* -------------------------------------------------------------- header */

  /**
   * Solid header once the page leaves the hero photograph, and out of the way
   * entirely while the visitor is reading downwards.
   */
  function initHeader() {
    var header = document.querySelector('.header')

    if (!header) return

    var navState = document.getElementById('nav-state')

    if (!useGsap) {
      var ticking = false

      function update() {
        header.classList.toggle('is-stuck', window.scrollY > 40)
        ticking = false
      }

      window.addEventListener(
        'scroll',
        function () {
          // Coalesced into one frame: a scroll handler that writes a class on
          // every event is the classic way to make a page feel heavy.
          if (ticking) return
          ticking = true
          window.requestAnimationFrame(update)
        },
        { passive: true },
      )

      update()

      return
    }

    ScrollTrigger.create({
      start: 40,
      end: 99999,
      toggleClass: { targets: header, className: 'is-stuck' },
    })

    /*
     * Hide on the way down, bring it back on the way up.
     *
     * Only past 260px, so the header never flickers while the visitor is
     * still looking at the hero, and never while the phone menu is open —
     * that panel hangs off the bottom of the header, so hiding one hides
     * the other and the tap appears to do nothing.
     */
    var shown = true
    var shift = gsap.quickTo(header, 'yPercent', { duration: 0.4, ease: 'power3.out' })

    function reveal() {
      if (shown) return
      shown = true
      shift(0)
    }

    ScrollTrigger.create({
      start: 260,
      end: 99999,
      onUpdate: function (self) {
        if (navState && navState.checked) {
          reveal()

          return
        }

        var goingDown = self.direction === 1

        if (goingDown === shown) {
          shown = !goingDown
          shift(goingDown ? -100 : 0)
        }
      },
      onLeaveBack: reveal,
    })

    if (navState) navState.addEventListener('change', reveal)
  }

  /* ---------------------------------------------------------------- hero */

  /** Crossfade the hero photographs. */
  function initHeroSlides() {
    var slides = $('.hero__media img')

    if (!slides.length) return

    slides[0].classList.add('is-active')

    // One photograph, or a visitor who asked for less motion: leave it still.
    if (slides.length < 2 || !motionOk) return

    var current = 0

    setInterval(function () {
      // Paused in a background tab — nothing is being watched, and the
      // repaints cost battery.
      if (document.hidden) return

      slides[current].classList.remove('is-active')
      current = (current + 1) % slides.length
      slides[current].classList.add('is-active')
    }, 6500)
  }

  /**
   * The hero's entrance, as one GSAP timeline.
   *
   * These elements are above the fold, so they are not scroll reveals at all
   * — a ScrollTrigger would simply fire them all at once on load. A timeline
   * gives the sequence somewhere to live and the headline its word stagger.
   */
  function initHeroIntro() {
    var hero = document.querySelector('.hero')

    if (!hero) return

    var items = $('[data-reveal]', hero)

    if (!items.length) return

    if (!useGsap) return

    claim(items, 'gsap-hero')

    var heading = hero.querySelector('h1')
    var words = heading ? splitWords(heading) : []

    var timeline = gsap.timeline({ defaults: { ease: 'power3.out' } })

    if (words.length) {
      // The heading itself is revealed in one step; the stagger happens on
      // the words inside it.
      gsap.set(heading, { opacity: 1, y: 0 })
      gsap.set(words, { opacity: 0, y: 26 })

      items = items.filter(function (el) { return el !== heading })
    }

    gsap.set(items, { opacity: 0, y: 26 })

    timeline
      .to(items, { opacity: 1, y: 0, duration: 0.9, stagger: 0.12 }, 0.15)

    if (words.length) {
      timeline.to(
        words,
        {
          opacity: 1,
          y: 0,
          duration: 1,
          stagger: 0.035,
          ease: 'power4.out',
          // The spans exist only to be staggered; once they have arrived,
          // drop the inline styles so the heading is plain text again.
          onComplete: function () { gsap.set(words, { clearProps: 'all' }) },
        },
        0.25,
      )
    }
  }

  /**
   * Drift the hero photograph as the page scrolls past it.
   *
   * The media layer is grown beyond the hero first, or translating it would
   * drag an empty strip into view at the top.
   */
  function initHeroParallax() {
    var media = document.querySelector('.hero__media')
    var hero = document.querySelector('.hero')

    if (!media || !hero || !useGsap) return

    gsap.set(media, { top: '-14%', bottom: '-14%' })

    gsap.to(media, {
      yPercent: 10,
      ease: 'none',
      scrollTrigger: {
        trigger: hero,
        start: 'top top',
        end: 'bottom top',
        scrub: true,
      },
    })
  }

  /* ------------------------------------------------------------- reveals */

  /**
   * Fade sections in as they enter the viewport.
   *
   * Once only — re-animating on every scroll past is the thing that makes
   * these effects tiresome by the third visit.
   */
  function initReveals() {
    var items = $('[data-reveal]').filter(function (el) { return !isClaimed(el) })

    if (!items.length) return

    if (!motionOk) {
      showNow(items)

      return
    }

    if (!useGsap) {
      legacyReveals(items)

      return
    }

    claim(items, 'gsap')

    items.forEach(function (el) { gsap.set(el, hiddenState(el)) })

    /*
     * batch() rather than a trigger each: elements crossing the line in the
     * same frame are animated as one call, which is what gives a row of
     * cards its sequence without the hand-maintained `--i` index the
     * stylesheet used to need.
     */
    ScrollTrigger.batch(items, {
      start: 'top 88%',
      once: true,
      onEnter: function (batch) {
        gsap.to(batch, {
          opacity: 1,
          x: 0,
          y: 0,
          scale: 1,
          duration: 0.85,
          stagger: 0.09,
          overwrite: 'auto',
          onComplete: function () {
            batch.forEach(function (el) {
              el.classList.add('is-in')
              // Hand the element back to the stylesheet: a page full of
              // permanently composited layers is a cost paid on every
              // subsequent scroll for an animation that has finished.
              el.style.willChange = 'auto'
            })
          },
        })
      },
    })
  }

  /** The pre-library reveal: an IntersectionObserver and a CSS transition. */
  function legacyReveals(items) {
    if (!('IntersectionObserver' in window)) {
      showNow(items)

      return
    }

    var observer = new IntersectionObserver(
      function (entries) {
        entries.forEach(function (entry) {
          if (!entry.isIntersecting) return
          entry.target.classList.add('is-in')
          observer.unobserve(entry.target)
        })
      },
      // A negative bottom margin holds the reveal until the element is
      // properly on screen, not clipping its first pixel.
      { rootMargin: '0px 0px -12% 0px', threshold: 0.05 },
    )

    items.forEach(function (el, index) {
      // Staggers children of the same parent, so a row of cards arrives in
      // sequence rather than all at once.
      var siblings = el.parentElement ? el.parentElement.children : []
      var position = Array.prototype.indexOf.call(siblings, el)
      el.style.setProperty('--i', Math.min(position < 0 ? index : position, 6))
      observer.observe(el)
    })
  }

  /* ------------------------------------------------------------- gallery */

  /**
   * The gallery enters outwards from the middle of the grid.
   *
   * anime's grid stagger is the reason this is not GSAP: give it the column
   * and row count and it works out each tile's delay from its position in
   * two dimensions, which read left-to-right would be a nested loop here.
   */
  function initGalleryReveal() {
    var tiles = $('.gallery [data-reveal]')

    if (!tiles.length) return

    if (!motionOk) {
      showNow(tiles)

      return
    }

    // No anime: leave them to initReveals, which runs after this.
    if (!useAnime) return

    claim(tiles, 'anime')

    var columns = columnCount(tiles)
    var rows = Math.ceil(tiles.length / columns)
    var gallery = tiles[0].parentElement || tiles[0]

    whenInView(gallery, function () {
      anime.animate(tiles, {
        opacity: [0, 1],
        scale: [0.92, 1],
        duration: 760,
        ease: 'out(3)',
        delay: anime.stagger(45, { grid: [columns, rows], from: 'center' }),
        onComplete: function () { showNow(tiles) },
      })
    })
  }

  /**
   * How many of these items sit on the first row.
   *
   * Measured rather than read from the stylesheet, which sets the column
   * count at three breakpoints and lets one tile in seven span two columns.
   */
  function columnCount(items) {
    if (items.length < 2) return items.length || 1

    var top = items[0].offsetTop
    var columns = 1

    for (var i = 1; i < items.length; i++) {
      if (items[i].offsetTop !== top) break
      columns++
    }

    return columns
  }

  /* ------------------------------------------------------------ counters */

  /** Count the hero figures up from zero when they first appear. */
  function initCounters() {
    var counters = $('[data-count]')

    if (!counters.length) return

    counters.forEach(function (el) {
      if (!motionOk) {
        paintCount(el, parseFloat(el.getAttribute('data-count')) || 0)

        return
      }

      whenInView(el, runCounter)
    })
  }

  function paintCount(el, value) {
    var target = el.getAttribute('data-count') || '0'
    // Match the precision the content editor wrote: "4.9" counts to one
    // decimal place, "1250" to none.
    var decimals = (String(target).split('.')[1] || '').length

    el.textContent = value.toFixed(decimals) + (el.getAttribute('data-suffix') || '')
  }

  function runCounter(el) {
    var target = parseFloat(el.getAttribute('data-count')) || 0

    if (useAnime) {
      // anime tweens a plain object as readily as an element, which is what
      // makes it the right tool for a number that is not a CSS property.
      var state = { value: 0 }

      anime.animate(state, {
        value: target,
        duration: 1600,
        ease: 'out(3)',
        onUpdate: function () { paintCount(el, state.value) },
        onComplete: function () { paintCount(el, target) },
      })

      return
    }

    var duration = 1100
    var started = null

    function step(now) {
      if (started === null) started = now

      var progress = Math.min((now - started) / duration, 1)
      // Ease-out cubic: fast at first, settling on the final figure.
      var eased = 1 - Math.pow(1 - progress, 3)

      paintCount(el, target * eased)

      if (progress < 1) window.requestAnimationFrame(step)
    }

    window.requestAnimationFrame(step)
  }

  /* ------------------------------------------------------------- marquee */

  /**
   * The scrolling band, sped up by how fast the page is being scrolled and
   * briefly reversed when the visitor scrolls back up.
   *
   * The stylesheet animates this on its own, which is what runs when GSAP is
   * absent or motion is reduced. Taking it over is the only way to modulate
   * the speed: a CSS animation's duration cannot be changed mid-flight
   * without restarting it.
   */
  function initMarquee() {
    var track = document.querySelector('.marquee__track')

    if (!track || !useGsap) return

    var marquee = track.parentElement

    // The content is rendered twice, so half a width is a seamless loop.
    track.style.animation = 'none'

    var loop = gsap.to(track, {
      xPercent: -50,
      duration: 32,
      ease: 'none',
      repeat: -1,
    })

    var settle = null

    ScrollTrigger.create({
      onUpdate: function (self) {
        var boost = clamp(1 + Math.abs(self.getVelocity()) / 1200, 1, 5)

        if (settle) settle.kill()

        // Direction follows the scroll: the band runs backwards while the
        // page does, then eases back to its resting speed.
        loop.timeScale(self.direction === 1 ? boost : -boost)
        settle = gsap.to(loop, { timeScale: 1, duration: 0.9, ease: 'power2.out', overwrite: true })
      },
    })

    if (!marquee) return

    function pause() { loop.pause() }
    function resume() { loop.resume() }

    if (useMotion && typeof Motion.hover === 'function') {
      // Motion's hover ignores touch, where there is no hover to speak of and
      // a synthesised one would leave the band stopped after a tap.
      Motion.hover(marquee, function () {
        pause()

        return resume
      })

      return
    }

    marquee.addEventListener('mouseenter', pause)
    marquee.addEventListener('mouseleave', resume)
  }

  /* ------------------------------------------------------------- buttons */

  /**
   * Springs under the pointer.
   *
   * Motion owns the transform on `.btn` once this runs — site.css drops its
   * own `:hover` lift and transform transition under `.js-motion` — because
   * a CSS transition and a spring fighting over one property produces the
   * mushy, slightly-late feel that makes a button seem broken.
   */
  function initButtons() {
    if (!useMotion || typeof Motion.hover !== 'function') return

    var spring = { type: 'spring', stiffness: 420, damping: 26, mass: 0.6 }

    function rest(el) {
      var hovering = typeof el.matches === 'function' && el.matches(':hover')

      Motion.animate(el, { y: hovering ? -2 : 0, scale: hovering ? 1.015 : 1 }, spring)
    }

    Motion.hover('.btn', function (el) {
      Motion.animate(el, { y: -2, scale: 1.015 }, spring)

      return function () { Motion.animate(el, { y: 0, scale: 1 }, spring) }
    })

    Motion.press('.btn', function (el) {
      Motion.animate(el, { scale: 0.965 }, { duration: 0.12, ease: 'easeOut' })

      return function () { rest(el) }
    })
  }

  /* ------------------------------------------------------------ lightbox */

  /** Open a gallery photograph full size. */
  function initLightbox() {
    var buttons = $('[data-lightbox]')

    if (!buttons.length) return

    var box = null
    var image = null
    var caption = null
    var close = null
    var opener = null

    // Bumped on every open and close, so a close animation that finishes
    // after the box has been reopened does not tear it down again.
    var token = 0

    /**
     * Built on first use, not on load.
     *
     * An <img> with no src sitting in every page is reported as a broken
     * image by anything that audits the document, and most visitors never
     * open a photograph at all.
     */
    function build() {
      if (box) return

      box = document.createElement('div')
      box.className = 'lightbox'
      box.setAttribute('role', 'dialog')
      box.setAttribute('aria-modal', 'true')
      box.setAttribute('aria-label', 'Photograph')
      box.innerHTML =
        '<button class="lightbox__close" type="button" aria-label="Close">&times;</button>' +
        '<figure style="margin:0"><img alt=""><figcaption></figcaption></figure>'

      document.body.appendChild(box)

      image = box.querySelector('img')
      caption = box.querySelector('figcaption')
      close = box.querySelector('.lightbox__close')

      close.addEventListener('click', hide)

      box.addEventListener('click', function (event) {
        if (event.target === box) hide()
      })
    }

    function open(button) {
      var source = button.querySelector('img')

      if (!source) return

      build()
      token++
      opener = button
      image.src = source.getAttribute('data-full') || source.src
      image.alt = source.alt || ''
      caption.textContent = source.alt || ''

      if (useMotion) {
        box.classList.add('is-open')
        Motion.animate(box, { opacity: [0, 1] }, { duration: 0.25, ease: 'easeOut' })
        Motion.animate(
          image,
          { opacity: [0, 1], scale: [0.9, 1] },
          { type: 'spring', stiffness: 260, damping: 24 },
        )
      } else {
        // A frame between inserting the element and adding the class, or the
        // browser has nothing to transition from and the overlay simply appears.
        window.requestAnimationFrame(function () {
          box.classList.add('is-open')
        })
      }

      // The page behind must not scroll under the overlay.
      document.body.style.overflow = 'hidden'
      close.focus()
    }

    function hide() {
      if (!box) return

      document.body.style.overflow = ''

      // Focus goes back where it came from, or a keyboard user is dropped at
      // the top of the document.
      if (opener) {
        opener.focus()
        opener = null
      }

      if (!useMotion) {
        box.classList.remove('is-open')

        return
      }

      var mine = ++token

      Motion.animate(image, { opacity: 0, scale: 0.94 }, { duration: 0.18, ease: 'easeIn' })
      Motion.animate(box, { opacity: 0 }, { duration: 0.22, ease: 'easeIn' }).finished.then(function () {
        if (mine !== token) return

        /*
         * Only the class comes off. Motion commits its final values to the
         * inline style after this resolves, so clearing them here does
         * nothing — and nothing needs clearing: `is-open` already hides the
         * overlay, and open() animates from an explicit starting value
         * rather than from whatever was left behind.
         */
        box.classList.remove('is-open')
      })
    }

    buttons.forEach(function (button) {
      button.addEventListener('click', function () { open(button) })
    })

    document.addEventListener('keydown', function (event) {
      if (event.key === 'Escape' && box && box.classList.contains('is-open')) hide()
    })
  }

  /* ----------------------------------------------------------------- nav */

  /** Close the phone menu after following a link within the page. */
  function initNav() {
    var state = document.getElementById('nav-state')

    if (!state) return

    $('.nav a').forEach(function (link) {
      link.addEventListener('click', function () { state.checked = false })
    })

    document.addEventListener('click', function (event) {
      if (!state.checked) return
      if (event.target.closest('.header__inner')) return
      state.checked = false
    })
  }

  /* ---------------------------------------------------------------- boot */

  function init() {
    initHeader()
    initHeroSlides()

    // Before initReveals: both claim their elements out of the general pool,
    // and initReveals takes whatever is left.
    initHeroIntro()
    initGalleryReveal()

    initHeroParallax()
    initReveals()
    initCounters()
    initMarquee()
    initButtons()
    initLightbox()
    initNav()

    /*
     * Hero photographs and gallery tiles are lazy-loaded and unsized, so the
     * document gets taller after this runs and every trigger position
     * measured above it is wrong by the difference.
     */
    if (useGsap) {
      window.addEventListener('load', function () { ScrollTrigger.refresh() })
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init)
  } else {
    init()
  }
})()
