/**
 * Theme-aware fireworks that launch, burst and fall for New Year's Day.
 *
 * Colours come from the `--bs-firework-color-*` custom properties generated for the active theme, so light and dark
 * palettes each get their own set and switching themes recolours later bursts. The canvas never takes pointer events,
 * so links stay clickable. The show stops while the window is unfocused, the document is hidden or festive cosmetics
 * are off. With reduced motion no animation runs. Frames run at the display refresh rate, falling back to 30 fps on
 * low-power devices or when rendering takes too long.
 */
(() => {
    'use strict'

    if (window.gewisFireworks) {
        window.gewisFireworks.destroy()
    }

    const canvas = document.getElementById('gewis-fireworks')
    const context = canvas instanceof HTMLCanvasElement ? canvas.getContext('2d') : null
    if (!(canvas instanceof HTMLCanvasElement) || null === context) {
        return
    }

    const MAX_DPR = 2
    const MAX_PIXELS = 4_000_000
    const FALLBACK_FRAME_MS = 33
    const SLOW_FRAME_MS = 8
    const SLOW_FRAME_SAMPLES = 60
    const MAX_FRAME_SECONDS = 0.05
    const MAX_ROCKETS = 4
    const MAX_PARTICLES = 1400
    const LOW_POWER_PARTICLES = 520
    const TRAIL_RATE = 30
    const FADE_RATE = 10
    const MIN_LAUNCH_DELAY = 0.45
    const MAX_LAUNCH_DELAY = 1.1
    const FALLBACK_COLORS = {
        dark: ['#ffd166', '#ff7b8a', '#7ae7ff', '#b39dff', '#8ef0a4', '#ff9f1c'],
        light: ['#b45309', '#be123c', '#1d4ed8', '#7c3aed', '#0f766e', '#15803d'],
    }
    const motionQuery = window.matchMedia('(prefers-reduced-motion: reduce)')
    const hardwareConcurrency = navigator.hardwareConcurrency || 0
    const deviceMemory = navigator.deviceMemory || 0
    const lowPowerDevice = (hardwareConcurrency > 0 && hardwareConcurrency <= 2)
        || (deviceMemory > 0 && deviceMemory <= 2)
    const particleLimit = lowPowerDevice ? LOW_POWER_PARTICLES : MAX_PARTICLES
    const clamp = (value, min, max) => Math.min(max, Math.max(min, value))
    const random = (min, max) => min + Math.random() * (max - min)
    const pick = (items) => items[Math.floor(Math.random() * items.length)]
    const easeOutQuad = (value) => 1 - (1 - value) * (1 - value)

    const parseColor = (value) => {
        const hex = /^#([0-9a-f]{3}|[0-9a-f]{6})$/i.exec(value)
        if (null !== hex) {
            let digits = hex[1]
            if (3 === digits.length) {
                digits = digits.split('').map(digit => digit + digit).join('')
            }

            return [
                Number.parseInt(digits.slice(0, 2), 16),
                Number.parseInt(digits.slice(2, 4), 16),
                Number.parseInt(digits.slice(4, 6), 16),
            ]
        }

        const rgb = /^rgba?\(\s*([0-9.]+)[,\s]+([0-9.]+)[,\s]+([0-9.]+)/i.exec(value)
        if (null !== rgb) {
            return [Number(rgb[1]), Number(rgb[2]), Number(rgb[3])]
        }

        return null
    }

    let width = 0
    let height = 0
    let scale = 1
    let particles = []
    let rockets = []
    let flashes = []
    let palette = readPalette()
    let time = 0
    let nextLaunch = 0.15
    let lastFrame = 0
    let frameId = 0
    let frameCap = lowPowerDevice ? FALLBACK_FRAME_MS : 0
    let averageRenderMs = 0
    let sampledFrames = 0
    let focused = 'visible' === document.visibilityState && document.hasFocus()
    let reducedMotion = motionQuery.matches
    let paletteDirty = false
    let resizeDirty = true

    function readPalette() {
        const style = window.getComputedStyle(canvas)
        const background = parseColor(style.getPropertyValue('--bs-body-bg').trim())
        const dark = null === background
            ? window.matchMedia('(prefers-color-scheme: dark)').matches
            : 0.2126 * background[0] + 0.7152 * background[1] + 0.0722 * background[2] < 140
        const colors = []

        for (let index = 1; index <= 6; index++) {
            const value = style.getPropertyValue(`--bs-firework-color-${index}`).trim()
            if ('' !== value) {
                colors.push(value)
            }
        }

        return {
            colors: colors.length > 0 ? colors : FALLBACK_COLORS[dark ? 'dark' : 'light'],
            dark,
        }
    }

    const applyPalette = () => {
        palette = readPalette()
    }

    const isPageActive = () => focused
        && 'visible' === document.visibilityState
        && 'off' !== document.documentElement.dataset.cosmetics
        && canvas.isConnected

    const shouldAnimate = () => isPageActive() && !reducedMotion

    const clearCanvas = () => {
        context.save()
        context.setTransform(1, 0, 0, 1, 0, 0)
        context.globalAlpha = 1
        context.globalCompositeOperation = 'source-over'
        context.clearRect(0, 0, canvas.width, canvas.height)
        context.restore()
    }

    const resetScene = () => {
        particles = []
        rockets = []
        flashes = []
        nextLaunch = time + 0.12
    }

    const resize = () => {
        const previousWidth = width
        const previousHeight = height
        width = Math.max(1, Math.round(canvas.clientWidth || window.innerWidth))
        height = Math.max(1, Math.round(canvas.clientHeight || window.innerHeight))
        scale = Math.max(
            0.75,
            Math.min(
                window.devicePixelRatio || 1,
                MAX_DPR,
                Math.sqrt(MAX_PIXELS / (width * height)),
            ),
        )
        canvas.width = Math.round(width * scale)
        canvas.height = Math.round(height * scale)
        context.setTransform(scale, 0, 0, scale, 0, 0)
        context.lineCap = 'round'
        context.lineJoin = 'round'

        if (previousWidth > 0 && previousHeight > 0 && (previousWidth !== width || previousHeight !== height)) {
            const ratioX = width / previousWidth
            const ratioY = height / previousHeight
            for (const particle of particles) {
                particle.x *= ratioX
                particle.y *= ratioY
                particle.prevX *= ratioX
                particle.prevY *= ratioY
                particle.vx *= ratioX
                particle.vy *= ratioY
            }
            for (const rocket of rockets) {
                rocket.x *= ratioX
                rocket.y *= ratioY
                rocket.prevX *= ratioX
                rocket.prevY *= ratioY
                rocket.startX *= ratioX
                rocket.startY *= ratioY
                rocket.targetX *= ratioX
                rocket.targetY *= ratioY
            }
            for (const flash of flashes) {
                flash.x *= ratioX
                flash.y *= ratioY
                flash.radius *= Math.min(ratioX, ratioY)
            }
        }
    }

    const createParticle = (x, y, vx, vy, options) => {
        const life = null === options.life ? 1 : options.life

        return {
            x,
            y,
            prevX: x - vx * 0.016,
            prevY: y - vy * 0.016,
            vx,
            vy,
            life,
            maxLife: life,
            gravity: options.gravity,
            drag: options.drag,
            size: options.size,
            color: options.color,
            twinkle: Boolean(options.twinkle),
            phase: Math.random() * Math.PI * 2,
            twinkleRate: random(9, 23),
        }
    }

    const addParticle = (particle) => {
        if (particles.length >= particleLimit) {
            return false
        }

        particles.push(particle)

        return true
    }

    const pickBurstType = () => {
        const roll = Math.random()

        if (roll < 0.32) {
            return 'peony'
        }
        if (roll < 0.58) {
            return 'chrysanthemum'
        }
        if (roll < 0.80) {
            return 'ring'
        }

        return 'willow'
    }

    const launchRocket = () => {
        if (rockets.length >= MAX_ROCKETS) {
            return
        }

        const startX = random(width * 0.1, width * 0.9)
        const targetX = clamp(startX + random(-width * 0.12, width * 0.12), width * 0.08, width * 0.92)
        const color = pick(palette.colors)
        const secondary = Math.random() < 0.45 ? pick(palette.colors) : color
        const trailColor = palette.colors[0]

        rockets.push({
            x: startX,
            y: height + 12,
            prevX: startX,
            prevY: height + 12,
            startX,
            startY: height + 12,
            targetX,
            targetY: random(height * 0.14, height * 0.46),
            duration: random(0.72, 1.15),
            progress: 0,
            trail: 0,
            sway: random(-1, 1) * width * 0.018,
            type: pickBurstType(),
            color,
            secondary,
            trailColor,
        })
    }

    const emitTrail = (rocket) => {
        const life = random(0.25, 0.5)

        addParticle(createParticle(
            rocket.x + random(-2, 2),
            rocket.y + random(-2, 2),
            random(-26, 26),
            random(12, 40),
            {
                life,
                gravity: 22,
                drag: 1.8,
                size: random(0.7, 1.4),
                color: rocket.trailColor,
            },
        ))
    }

    const addBurst = (rocket) => {
        const unit = Math.min(width, height)
        const baseCount = Math.round(clamp(width / 11, 52, 120)) * (lowPowerDevice ? 0.7 : 1)
        const pickBurstColor = (secondaryChance) => Math.random() < secondaryChance
            ? rocket.secondary
            : rocket.color
        const remaining = particleLimit - particles.length
        if (remaining <= 0) {
            return
        }

        flashes.push({
            x: rocket.x,
            y: rocket.y,
            life: 0.32,
            maxLife: 0.32,
            radius: unit * 0.07,
            color: rocket.color,
        })

        if ('ring' === rocket.type) {
            const count = Math.min(Math.round(baseCount * 0.75), remaining)
            const speed = unit * random(0.32, 0.39)
            const flatten = random(0.35, 0.75)
            const rotation = random(-0.6, 0.6)
            const cos = Math.cos(rotation)
            const sin = Math.sin(rotation)
            const life = random(1.1, 1.4)

            for (let i = 0; i < count; i++) {
                const angle = (i / count) * Math.PI * 2 + random(-0.015, 0.015)
                const velocity = speed * random(0.97, 1.03)
                const vx = Math.cos(angle) * velocity
                const vy = Math.sin(angle) * velocity * flatten
                const twinkle = Math.random() < 0.12

                addParticle(createParticle(
                    rocket.x,
                    rocket.y,
                    vx * cos - vy * sin,
                    vx * sin + vy * cos,
                    {
                        life: life * (twinkle ? random(1.05, 1.2) : random(0.9, 1.05)),
                        gravity: random(42, 62),
                        drag: random(1.15, 1.4),
                        size: random(1.2, 2.2),
                        color: pickBurstColor(0.15),
                        twinkle,
                    },
                ))
            }

            const coreCount = Math.min(Math.round(baseCount * 0.2), particleLimit - particles.length)
            for (let i = 0; i < coreCount; i++) {
                const angle = Math.random() * Math.PI * 2
                const velocity = speed * random(0.18, 0.4)

                addParticle(createParticle(
                    rocket.x,
                    rocket.y,
                    Math.cos(angle) * velocity,
                    Math.sin(angle) * velocity,
                    {
                        life: random(0.8, 1.1),
                        gravity: random(45, 65),
                        drag: random(1.2, 1.45),
                        size: random(1.1, 2),
                        color: rocket.secondary === rocket.color ? rocket.color : pickBurstColor(0.75),
                        twinkle: Math.random() < 0.2,
                    },
                ))
            }

            return
        }

        if ('willow' === rocket.type) {
            const count = Math.min(Math.round(baseCount * 0.8), remaining)
            const speed = unit * random(0.21, 0.27)
            const life = random(1.8, 2.35)

            for (let i = 0; i < count; i++) {
                const angle = Math.random() * Math.PI * 2
                const velocity = speed * (0.55 + 0.45 * Math.sqrt(Math.random()))

                addParticle(createParticle(
                    rocket.x,
                    rocket.y,
                    Math.cos(angle) * velocity,
                    Math.sin(angle) * velocity,
                    {
                        life: life * random(0.85, 1.1),
                        gravity: random(105, 150),
                        drag: random(0.6, 0.85),
                        size: random(1, 1.8),
                        color: pickBurstColor(0.2),
                    },
                ))
            }

            return
        }

        const chrysanthemum = 'chrysanthemum' === rocket.type
        const count = Math.min(
            Math.round(baseCount * (chrysanthemum ? 1.1 : random(0.85, 1.1))),
            remaining,
        )
        const speed = unit * (chrysanthemum ? random(0.31, 0.38) : random(0.33, 0.42))
        const life = chrysanthemum ? random(1.45, 1.9) : random(1.15, 1.55)

        for (let i = 0; i < count; i++) {
            const angle = Math.random() * Math.PI * 2
            const velocity = speed * (0.4 + 0.6 * Math.sqrt(Math.random()))
            const twinkle = Math.random() < (chrysanthemum ? 0.12 : 0.18)

            addParticle(createParticle(
                rocket.x,
                rocket.y,
                Math.cos(angle) * velocity,
                Math.sin(angle) * velocity,
                {
                    life: life * (twinkle ? random(1.05, 1.25) : random(0.85, 1.1)),
                    gravity: chrysanthemum ? random(50, 70) : random(42, 62),
                    drag: chrysanthemum ? random(0.9, 1.1) : random(1.15, 1.4),
                    size: chrysanthemum ? random(1.1, 2.1) : random(1.2, 2.4),
                    color: pickBurstColor(0.22),
                    twinkle,
                },
            ))
        }
    }

    const update = (dt) => {
        time += dt

        if (rockets.length < MAX_ROCKETS && time >= nextLaunch) {
            launchRocket()
            nextLaunch = time + random(MIN_LAUNCH_DELAY, MAX_LAUNCH_DELAY)
        }

        rockets = rockets.filter(rocket => {
            rocket.progress += dt
            const progress = Math.min(1, rocket.progress / rocket.duration)
            const eased = easeOutQuad(progress)
            rocket.prevX = rocket.x
            rocket.prevY = rocket.y
            rocket.x = rocket.startX + (rocket.targetX - rocket.startX) * eased
                + Math.sin(progress * Math.PI * 2) * rocket.sway
            rocket.y = rocket.startY + (rocket.targetY - rocket.startY) * eased
            rocket.trail += dt * TRAIL_RATE
            while (rocket.trail >= 1) {
                emitTrail(rocket)
                rocket.trail -= 1
            }

            if (rocket.progress >= rocket.duration) {
                addBurst(rocket)

                return false
            }

            return true
        })

        particles = particles.filter(particle => {
            particle.life -= dt
            if (particle.life <= 0) {
                return false
            }

            particle.prevX = particle.x
            particle.prevY = particle.y
            const damping = Math.exp(-particle.drag * dt)
            particle.vx *= damping
            particle.vy = (particle.vy + particle.gravity * dt) * damping
            particle.x += particle.vx * dt
            particle.y += particle.vy * dt

            return particle.x > -100
                && particle.x < width + 100
                && particle.y < height + 100
        })

        flashes = flashes.filter(flash => {
            flash.life -= dt

            return flash.life > 0
        })
    }

    const render = (dt) => {
        context.globalCompositeOperation = 'destination-out'
        context.globalAlpha = 1
        context.fillStyle = `rgba(0, 0, 0, ${1 - Math.exp(-FADE_RATE * dt)})`
        context.fillRect(0, 0, width, height)

        context.globalCompositeOperation = palette.dark ? 'lighter' : 'source-over'

        for (const flash of flashes) {
            const ratio = flash.life / flash.maxLife
            const radius = flash.radius * (1 + (1 - ratio) * 2.4)
            const gradient = context.createRadialGradient(flash.x, flash.y, 0, flash.x, flash.y, radius)
            gradient.addColorStop(0, flash.color)
            gradient.addColorStop(1, 'rgba(0, 0, 0, 0)')
            context.globalAlpha = ratio * 0.55
            context.fillStyle = gradient
            context.beginPath()
            context.arc(flash.x, flash.y, radius, 0, Math.PI * 2)
            context.fill()
        }

        if (!lowPowerDevice) {
            context.globalCompositeOperation = 'lighter'

            for (const particle of particles) {
                const ratio = particle.life / particle.maxLife
                let alpha = Math.min(1, ratio * 1.5)
                if (particle.twinkle) {
                    alpha *= 0.35 + 0.65 * Math.abs(Math.sin(time * particle.twinkleRate + particle.phase))
                }
                if (alpha < 0.06) {
                    continue
                }

                context.globalAlpha = alpha * 0.22
                context.strokeStyle = particle.color
                context.lineWidth = particle.size * (1.4 + 0.9 * ratio)
                context.beginPath()
                context.moveTo(particle.prevX, particle.prevY)
                context.lineTo(particle.x, particle.y)
                context.stroke()
            }
        }

        context.globalCompositeOperation = 'source-over'

        for (const particle of particles) {
            const ratio = particle.life / particle.maxLife
            let alpha = Math.min(1, ratio * 1.5)
            if (particle.twinkle) {
                alpha *= 0.35 + 0.65 * Math.abs(Math.sin(time * particle.twinkleRate + particle.phase))
            }
            if (alpha < 0.02) {
                continue
            }

            context.globalAlpha = alpha
            context.strokeStyle = particle.color
            context.lineWidth = particle.size * (0.55 + 0.45 * ratio)
            context.beginPath()
            context.moveTo(particle.prevX, particle.prevY)
            context.lineTo(particle.x, particle.y)
            context.stroke()
        }

        for (const rocket of rockets) {
            context.globalAlpha = 1
            context.strokeStyle = rocket.trailColor
            context.lineWidth = 2.2
            context.beginPath()
            context.moveTo(rocket.prevX, rocket.prevY)
            context.lineTo(rocket.x, rocket.y)
            context.stroke()
        }

        context.globalAlpha = 1
        context.globalCompositeOperation = 'source-over'
    }

    const tick = (now) => {
        frameId = window.requestAnimationFrame(tick)
        if (0 !== frameCap && now - lastFrame < frameCap) {
            return
        }

        const dt = Math.min((now - lastFrame) / 1000, MAX_FRAME_SECONDS)
        lastFrame = now
        if (resizeDirty) {
            resize()
            resizeDirty = false
        }
        if (paletteDirty) {
            applyPalette()
            paletteDirty = false
        }

        const renderStarted = window.performance.now()
        update(dt)
        render(dt)
        if (0 === frameCap) {
            const renderMs = window.performance.now() - renderStarted
            averageRenderMs = 0 === sampledFrames
                ? renderMs
                : averageRenderMs * 0.9 + renderMs * 0.1
            sampledFrames += 1
            if (sampledFrames >= SLOW_FRAME_SAMPLES && averageRenderMs > SLOW_FRAME_MS) {
                frameCap = FALLBACK_FRAME_MS
            }
        }
    }

    const start = () => {
        if (0 !== frameId) {
            return
        }

        lastFrame = window.performance.now()
        frameId = window.requestAnimationFrame(tick)
    }

    const stop = () => {
        if (0 !== frameId) {
            window.cancelAnimationFrame(frameId)
            frameId = 0
        }
    }

    const sync = () => {
        if (!isPageActive()) {
            stop()

            return
        }

        if (resizeDirty) {
            resize()
            resizeDirty = false
        }
        if (paletteDirty) {
            applyPalette()
            paletteDirty = false
        }
        if (!shouldAnimate()) {
            stop()
            clearCanvas()

            return
        }

        start()
    }

    const onFocus = () => {
        focused = true
        sync()
    }

    const onBlur = () => {
        focused = false
        sync()
    }

    const onVisibilityChange = () => {
        focused = 'visible' === document.visibilityState && document.hasFocus()
        sync()
    }

    const onThemeChange = () => {
        paletteDirty = true
        if (!isPageActive()) {
            return
        }

        applyPalette()
        paletteDirty = false
    }

    const onMotionChange = (event) => {
        reducedMotion = event.matches
        if (reducedMotion) {
            resetScene()
            clearCanvas()
        }
        sync()
    }

    const onResize = () => {
        resizeDirty = true
        if (isPageActive()) {
            sync()
        }
    }

    const cosmeticsObserver = new MutationObserver(sync)
    let api = null

    const destroy = () => {
        stop()
        window.removeEventListener('focus', onFocus)
        window.removeEventListener('blur', onBlur)
        document.removeEventListener('visibilitychange', onVisibilityChange)
        window.removeEventListener('gewis:themechange', onThemeChange)
        window.removeEventListener('resize', onResize)
        motionQuery.removeEventListener('change', onMotionChange)
        cosmeticsObserver.disconnect()
        if (window.gewisFireworks === api) {
            delete window.gewisFireworks
        }
    }
    api = { destroy }

    window.addEventListener('focus', onFocus)
    window.addEventListener('blur', onBlur)
    document.addEventListener('visibilitychange', onVisibilityChange)
    window.addEventListener('gewis:themechange', onThemeChange)
    window.addEventListener('resize', onResize)
    motionQuery.addEventListener('change', onMotionChange)
    cosmeticsObserver.observe(document.documentElement, {
        attributes: true,
        attributeFilter: ['data-cosmetics'],
    })
    window.gewisFireworks = api
    sync()
})()
