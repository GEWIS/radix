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
    const MIN_LAUNCH_DELAY = 0.45
    const MAX_LAUNCH_DELAY = 1.1
    const FALLBACK_COLORS = {
        dark: ['#ffd166', '#ff7b8a', '#7ae7ff', '#b39dff', '#8ef0a4', '#ff9f1c'],
        light: ['#b45309', '#be123c', '#1d4ed8', '#7c3aed', '#0f766e', '#15803d'],
    }
    const GEWIS_LOGO_PATHS = [
        'M179.2 631.7h30.1l65.2 44.1c.8-4.8 1.3-9.7 1.3-14.8 0-49.4-40-89.4-89.4-89.4-38.1 0-70.5 23.8-83.4 57.3l90.8 61.4h-30.1l-65.4-44.2c-.8 4.9-1.3 9.8-1.3 14.9 0 49.4 40 89.4 89.4 89.4 38.1 0 70.5-23.9 83.4-57.4zM201.1 558.2l54.3-176.3H117.5l54.2 176.3zM259.8 367.2l54.4-176.3h-69L215.8 279l-29.3-66-29.4 66-29.4-88.1H58.8l54.1 176.3h44.2l29.4-66.1 29.3 66.1z',
        'M201.1 367.2v-14.7h-29.4v14.7zM318.6 176.3l11.4-36.7h-77.5v-36.9h88.8l9-29.3h-97.8V36.7h109L372.9 0H193.8v176.3zM179.2 176.3V88.1h-58.9v36.7h22v14.8h-31.8L76.3 36.7h66V44h36.9V0H0l54.2 176.3z',
    ]
    const GEWIS_LOGO_SVG = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 372.9 750.4" fill-rule="evenodd"><path d="${GEWIS_LOGO_PATHS[0]}"/><path d="${GEWIS_LOGO_PATHS[1]}"/></svg>`
    const GEWIS_LOGO_STRETCH_X = 1.45
    const GEWIS_LOGO_STRETCH_Y = 0.75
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
    let gewisLogoPoints = null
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
            vx,
            vy,
            life,
            maxLife: life,
            gravity: options.gravity,
            drag: options.drag,
            size: options.size,
            color: options.color,
            twinkle: Boolean(options.twinkle),
            splitAt: options.splitAt ?? 0,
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

    const logoImage = new Image()
    logoImage.onload = () => {
        const logoHeight = 240
        const logoWidth = Math.round(logoHeight * 0.497)
        const canvas = document.createElement('canvas')
        canvas.width = logoWidth
        canvas.height = logoHeight
        const logoContext = canvas.getContext('2d')
        if (null === logoContext) {
            gewisLogoPoints = []

            return
        }

        logoContext.drawImage(logoImage, 0, 0, logoWidth, logoHeight)
        const data = logoContext.getImageData(0, 0, logoWidth, logoHeight).data
        const points = []
        for (let y = 0; y < logoHeight; y++) {
            for (let x = 0; x < logoWidth; x++) {
                if (data[(y * logoWidth + x) * 4 + 3] > 128) {
                    points.push([
                        ((x - logoWidth / 2) / (logoHeight / 2)) * GEWIS_LOGO_STRETCH_X,
                        ((y - logoHeight / 2) / (logoHeight / 2)) * GEWIS_LOGO_STRETCH_Y,
                    ])
                }
            }
        }

        gewisLogoPoints = points
    }
    logoImage.src = `data:image/svg+xml,${encodeURIComponent(GEWIS_LOGO_SVG)}`

    const getGewisLogoPoints = () => gewisLogoPoints ?? []

    const pickBurstType = () => {
        const roll = Math.random()

        if (roll < 0.10) {
            return 'peony'
        }
        if (roll < 0.18) {
            return 'chrysanthemum'
        }
        if (roll < 0.26) {
            return 'ring'
        }
        if (roll < 0.33) {
            return 'willow'
        }
        if (roll < 0.41) {
            return 'palm'
        }
        if (roll < 0.48) {
            return 'heart'
        }
        if (roll < 0.54) {
            return 'crackle'
        }
        if (roll < 0.60) {
            return 'crossette'
        }
        if (roll < 0.69) {
            return 'infinity'
        }
        if (roll < 0.78) {
            return 'spiral'
        }
        if (roll < 0.87) {
            return 'star'
        }
        if (roll < 0.95) {
            return 'sierpinski'
        }

        return 'gewis'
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
        const type = pickBurstType()
        const targetY = 'gewis' === type
            ? random(height * 0.3, height * 0.52)
            : random(height * 0.14, height * 0.46)

        rockets.push({
            x: startX,
            y: height + 12,
            prevX: startX,
            prevY: height + 12,
            startX,
            startY: height + 12,
            targetX,
            targetY,
            duration: random(0.72, 1.15),
            progress: 0,
            trail: 0,
            sway: random(-1, 1) * width * 0.018,
            type,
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
            life: 0.24,
            maxLife: 0.24,
            radius: unit * 0.03,
            color: rocket.color,
        })

        if ('infinity' === rocket.type) {
            const count = Math.min(Math.round(baseCount * 0.95), remaining)
            const speed = unit * random(0.3, 0.36)

            for (let i = 0; i < count; i++) {
                const t = (i / count) * Math.PI * 2 + random(-0.01, 0.01)
                const x = Math.cos(t)
                const y = Math.sin(2 * t) * 0.55
                const velocity = speed * random(0.96, 1.03)
                const twinkle = Math.random() < 0.12

                addParticle(createParticle(
                    rocket.x,
                    rocket.y,
                    x * velocity,
                    y * velocity,
                    {
                        life: random(1.15, 1.45) * (twinkle ? 1.12 : 1),
                        gravity: random(34, 44),
                        drag: random(1.15, 1.28),
                        size: random(1.2, 1.9),
                        color: pickBurstColor(0.15),
                        twinkle,
                    },
                ))
            }

            return
        }

        if ('spiral' === rocket.type) {
            const count = Math.min(Math.round(baseCount * 1.15), remaining)
            const speed = unit * random(0.32, 0.38)
            const perArm = Math.max(1, Math.round(count / 2))
            const life = random(1.3, 1.6)

            for (let arm = 0; arm < 2; arm++) {
                const color = 0 === arm ? rocket.color : rocket.secondary

                for (let i = 0; i < perArm; i++) {
                    const progress = (i + Math.random()) / perArm
                    const radius = 0.16 + 0.84 * progress
                    const angle = progress * Math.PI * 2 * 1.6 + arm * Math.PI
                    const velocity = speed * radius * random(0.97, 1.03)
                    const twinkle = Math.random() < 0.1

                    addParticle(createParticle(
                        rocket.x,
                        rocket.y,
                        Math.cos(angle) * velocity,
                        Math.sin(angle) * velocity,
                        {
                            life: life * random(0.9, 1.08) * (twinkle ? 1.1 : 1),
                            gravity: random(32, 46),
                            drag: random(1.15, 1.3),
                            size: random(1.1, 1.9),
                            color,
                            twinkle,
                        },
                    ))
                }
            }

            return
        }

        if ('star' === rocket.type) {
            const count = Math.min(Math.round(baseCount * 0.9), remaining)
            const speed = unit * random(0.3, 0.36)
            const vertices = []
            const life = random(1.15, 1.45)

            for (let i = 0; i < 10; i++) {
                const radius = 0 === i % 2 ? 1 : 0.42
                const angle = -Math.PI / 2 + i * Math.PI / 5
                vertices.push({
                    x: Math.cos(angle) * radius,
                    y: Math.sin(angle) * radius,
                })
            }

            for (let i = 0; i < count; i++) {
                const position = (i / count) * vertices.length
                const segment = Math.floor(position)
                const mix = position - segment
                const start = vertices[segment]
                const end = vertices[(segment + 1) % vertices.length]
                const x = start.x + (end.x - start.x) * mix
                const y = start.y + (end.y - start.y) * mix
                const velocity = speed * random(0.97, 1.03)
                const twinkle = Math.random() < 0.12

                addParticle(createParticle(
                    rocket.x,
                    rocket.y,
                    x * velocity,
                    y * velocity,
                    {
                        life: life * (twinkle ? 1.1 : 1),
                        gravity: random(34, 46),
                        drag: random(1.15, 1.28),
                        size: random(1.2, 1.9),
                        color: pickBurstColor(0.12),
                        twinkle,
                    },
                ))
            }

            return
        }

        if ('sierpinski' === rocket.type) {
            const count = Math.min(Math.round(baseCount * 1.3), remaining)
            const speed = unit * random(0.3, 0.36)
            const vertices = [
                { x: 0, y: -1 },
                { x: -0.866, y: 0.5 },
                { x: 0.866, y: 0.5 },
            ]
            const settle = count * 4
            let x = 0
            let y = 0

            for (let i = 0; i < settle + count; i++) {
                const vertex = vertices[Math.floor(Math.random() * 3)]
                x = (x + vertex.x) / 2
                y = (y + vertex.y) / 2
                if (i < settle) {
                    continue
                }

                const velocity = speed * random(0.98, 1.02)
                addParticle(createParticle(
                    rocket.x,
                    rocket.y,
                    x * velocity,
                    y * velocity,
                    {
                        life: random(1.2, 1.5),
                        gravity: random(26, 36),
                        drag: random(1.15, 1.25),
                        size: random(1, 1.7),
                        color: pickBurstColor(0.25),
                        twinkle: Math.random() < 0.15,
                    },
                ))
            }

            return
        }

        if ('gewis' === rocket.type) {
            const points = getGewisLogoPoints()
            if (0 === points.length) {
                return
            }

            const count = Math.min(Math.round(baseCount * 3), remaining)
            const speed = unit * random(0.29, 0.35)
            const drag = random(0.85, 1)
            const gravity = random(10, 18)
            const life = random(1.6, 1.9)

            for (let i = 0; i < count; i++) {
                const point = points[Math.floor(((i + Math.random()) * points.length) / count)]
                const velocity = speed * random(0.98, 1.02)
                const twinkle = Math.random() < 0.08

                addParticle(createParticle(
                    rocket.x,
                    rocket.y,
                    point[0] * velocity,
                    point[1] * velocity,
                    {
                        life: life * (twinkle ? 1.08 : random(0.94, 1.04)),
                        gravity,
                        drag,
                        size: random(1.1, 1.9),
                        color: pickBurstColor(0.08),
                        twinkle,
                    },
                ))
            }

            return
        }

        if ('palm' === rocket.type) {
            const count = Math.min(Math.round(baseCount * 0.55), remaining)
            const speed = unit * random(0.24, 0.31)

            for (let i = 0; i < count; i++) {
                const angle = random(-Math.PI * 0.88, -Math.PI * 0.12)
                const velocity = speed * random(0.7, 1.05)

                addParticle(createParticle(
                    rocket.x,
                    rocket.y,
                    Math.cos(angle) * velocity,
                    Math.sin(angle) * velocity,
                    {
                        life: random(1.6, 2.05),
                        gravity: random(105, 145),
                        drag: random(0.6, 0.8),
                        size: random(1.7, 2.8),
                        color: pickBurstColor(0.12),
                    },
                ))
            }

            return
        }

        if ('heart' === rocket.type) {
            const count = Math.min(Math.round(baseCount * 0.9), remaining)
            const speed = unit * random(0.28, 0.34)

            for (let i = 0; i < count; i++) {
                const t = (i / count) * Math.PI * 2 + random(-0.015, 0.015)
                const hx = Math.sin(t) ** 3
                const hy = -(13 * Math.cos(t) - 5 * Math.cos(2 * t) - 2 * Math.cos(3 * t) - Math.cos(4 * t)) / 17
                const velocity = speed * random(0.94, 1.03)
                const twinkle = Math.random() < 0.1

                addParticle(createParticle(
                    rocket.x,
                    rocket.y,
                    hx * velocity,
                    hy * velocity,
                    {
                        life: random(1.25, 1.55) * (twinkle ? 1.1 : 1),
                        gravity: random(36, 48),
                        drag: random(1.2, 1.3),
                        size: random(1.3, 2.1),
                        color: pickBurstColor(0.12),
                        twinkle,
                    },
                ))
            }

            return
        }

        if ('crackle' === rocket.type) {
            const count = Math.min(Math.round(baseCount * 1.2), remaining)
            const speed = unit * random(0.26, 0.33)

            for (let i = 0; i < count; i++) {
                const angle = Math.random() * Math.PI * 2
                const velocity = speed * (0.35 + 0.65 * Math.sqrt(Math.random()))

                addParticle(createParticle(
                    rocket.x,
                    rocket.y,
                    Math.cos(angle) * velocity,
                    Math.sin(angle) * velocity,
                    {
                        life: random(0.75, 1.1),
                        gravity: random(40, 60),
                        drag: random(1.1, 1.35),
                        size: random(0.9, 1.6),
                        color: pickBurstColor(0.3),
                        twinkle: true,
                    },
                ))
            }

            return
        }

        if ('crossette' === rocket.type) {
            const count = Math.min(Math.round(baseCount * 0.55), remaining)
            const speed = unit * random(0.28, 0.34)

            for (let i = 0; i < count; i++) {
                const angle = Math.random() * Math.PI * 2
                const velocity = speed * random(0.88, 1.04)
                const life = random(1, 1.25)

                addParticle(createParticle(
                    rocket.x,
                    rocket.y,
                    Math.cos(angle) * velocity,
                    Math.sin(angle) * velocity,
                    {
                        life,
                        gravity: random(48, 64),
                        drag: random(1.05, 1.25),
                        size: random(1.5, 2.3),
                        color: pickBurstColor(0.18),
                        splitAt: life * random(0.4, 0.55),
                    },
                ))
            }

            return
        }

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

        const born = []
        particles = particles.filter(particle => {
            particle.life -= dt
            if (particle.life <= 0) {
                return false
            }

            if (particle.splitAt > 0 && particle.life <= particle.splitAt) {
                const speed = Math.max(40, Math.hypot(particle.vx, particle.vy) * 0.8)
                const baseAngle = Math.atan2(particle.vy, particle.vx)
                for (let i = 0; i < 4; i++) {
                    const angle = baseAngle + i * Math.PI / 2 + random(-0.15, 0.15)
                    born.push(createParticle(
                        particle.x,
                        particle.y,
                        Math.cos(angle) * speed,
                        Math.sin(angle) * speed,
                        {
                            life: random(0.55, 0.85),
                            gravity: random(48, 68),
                            drag: random(1.2, 1.45),
                            size: random(0.9, 1.5),
                            color: particle.color,
                            twinkle: Math.random() < 0.2,
                        },
                    ))
                }

                return false
            }

            const damping = Math.exp(-particle.drag * dt)
            particle.vx *= damping
            particle.vy = (particle.vy + particle.gravity * dt) * damping
            particle.x += particle.vx * dt
            particle.y += particle.vy * dt

            return particle.x > -100
                && particle.x < width + 100
                && particle.y < height + 100
        })
        for (const particle of born) {
            addParticle(particle)
        }

        flashes = flashes.filter(flash => {
            flash.life -= dt

            return flash.life > 0
        })
    }

    const render = () => {
        context.globalCompositeOperation = 'source-over'
        context.globalAlpha = 1
        context.clearRect(0, 0, width, height)

        for (const flash of flashes) {
            const ratio = flash.life / flash.maxLife
            const radius = flash.radius * (1 + (1 - ratio) * 1.6)
            const gradient = context.createRadialGradient(flash.x, flash.y, 0, flash.x, flash.y, radius)
            gradient.addColorStop(0, flash.color)
            gradient.addColorStop(1, 'rgba(0, 0, 0, 0)')
            context.globalAlpha = ratio * 0.18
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

                context.globalAlpha = alpha * 0.09
                context.strokeStyle = particle.color
                context.lineWidth = particle.size * (1.1 + 0.7 * ratio)
                context.beginPath()
                context.moveTo(particle.x - particle.vx * 0.028, particle.y - particle.vy * 0.028)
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
            context.moveTo(particle.x - particle.vx * 0.028, particle.y - particle.vy * 0.028)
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
        render()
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
