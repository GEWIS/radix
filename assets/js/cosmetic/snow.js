/**
 * Theme-aware snow that falls, drifts along the bottom of the viewport and settles on the top edge of visible panels.
 *
 * Colours come from the `--bs-snow-*` custom properties generated for the active theme, so light and dark palettes
 * each get their own flakes and drifts, and switching themes recolours the effect. The canvas never takes pointer
 * events, so links stay clickable, and moving the pointer over a drift clears it. The animation stops while the
 * window is unfocused, the document is hidden, or festive cosmetics are off. With reduced motion only the settled
 * snow is drawn, without falling flakes. Frames run at the display refresh rate, falling back to 30 fps on
 * low-power devices or when rendering takes too long. The canvas follows the page scroll so snow stays attached to
 * panels while the page overscrolls its bounds.
 */
(() => {
    'use strict'

    if (window.gewisSnow) {
        window.gewisSnow.destroy()
    }

    const canvas = document.getElementById('gewis-snow')
    const context = canvas instanceof HTMLCanvasElement ? canvas.getContext('2d') : null
    if (!(canvas instanceof HTMLCanvasElement) || null === context) {
        return
    }

    const SURFACE_SELECTOR = '.panel'
    const FALLBACK_FRAME_MS = 33
    const SLOW_FRAME_MS = 8
    const SLOW_FRAME_SAMPLES = 60
    const COLUMN_WIDTH = 8
    const MAX_DPR = 2
    const MAX_PIXELS = 4_000_000
    const FLAKES_PER_AREA = 1 / 22_000
    const MIN_FLAKES = 24
    const MAX_FLAKES = 64
    const SPREAD = 4
    const SPREAD_SIGMA = 1.8
    const MIN_PILE = 20
    const MAX_PILE = 44
    const PILE_RATIO = 0.045
    const SURFACE_MIN_WIDTH = 80
    const MAX_SURFACE_PILE = 12
    const SURFACE_SCAN_SECONDS = 0.5
    const BRUSH_RADIUS = 32
    const BRUSH_RATE = 28
    const SPRITE_SIZE = 24
    const SPRITE_CORE_RADIUS = 2.5
    const FALLBACK_PALETTE = {
        flake: '#e6f2fb',
        flakeShadow: 'rgba(127, 196, 255, 0.55)',
        ground: '#e6f2fb',
        groundShade: '#9bc9ef',
        groundEdge: 'rgba(191, 227, 255, 0.75)',
    }
    const spreadWeights = (() => {
        const weights = []
        let sum = 0

        for (let offset = -SPREAD; offset <= SPREAD; offset++) {
            const weight = Math.exp(-(offset * offset) / (2 * SPREAD_SIGMA * SPREAD_SIGMA))
            weights.push(weight)
            sum += weight
        }

        return weights.map(weight => weight / sum)
    })()
    const motionQuery = window.matchMedia('(prefers-reduced-motion: reduce)')
    const hardwareConcurrency = navigator.hardwareConcurrency || 0
    const deviceMemory = navigator.deviceMemory || 0
    const lowPowerDevice = (hardwareConcurrency > 0 && hardwareConcurrency <= 2)
        || (deviceMemory > 0 && deviceMemory <= 2)

    let width = 0
    let height = 0
    let scale = 1
    let heights = new Float32Array(0)
    let maxPile = MIN_PILE
    let flakes = []
    let palette = FALLBACK_PALETTE
    let flakeSprite = null
    let time = 0
    let lastFrame = 0
    let frameId = 0
    let lastSurfaceScan = 0
    let frameCap = lowPowerDevice ? FALLBACK_FRAME_MS : 0
    let averageRenderMs = 0
    let sampledFrames = 0
    let focused = 'visible' === document.visibilityState && document.hasFocus()
    let reducedMotion = motionQuery.matches
    let canvasOffset = Number.NaN
    let paletteDirty = true
    let resizeDirty = true
    let surfacesNeedScan = true
    let rectsDirty = false
    let pointer = null
    const surfaceStates = new Map()
    const visibleSurfaces = []

    const clamp = (value, min, max) => Math.min(max, Math.max(min, value))

    const isPageActive = () => focused
        && 'visible' === document.visibilityState
        && 'off' !== document.documentElement.dataset.cosmetics
        && canvas.isConnected

    const shouldAnimate = () => isPageActive() && !reducedMotion

    const positionCanvas = () => {
        const offset = window.scrollY
        if (offset === canvasOffset) {
            return
        }

        canvasOffset = offset
        canvas.style.transform = `translateY(${offset}px)`
    }

    const readPalette = () => {
        const style = window.getComputedStyle(canvas)
        const read = (name, fallback) => style.getPropertyValue(name).trim() || fallback

        return {
            flake: read('--bs-snow-flake', FALLBACK_PALETTE.flake),
            flakeShadow: read('--bs-snow-flake-shadow', FALLBACK_PALETTE.flakeShadow),
            ground: read('--bs-snow-ground', FALLBACK_PALETTE.ground),
            groundShade: read('--bs-snow-ground-shade', FALLBACK_PALETTE.groundShade),
            groundEdge: read('--bs-snow-ground-edge', FALLBACK_PALETTE.groundEdge),
        }
    }

    const applyPalette = () => {
        palette = readPalette()
        flakeSprite = createFlakeSprite()
    }

    const createFlakeSprite = () => {
        const resolution = Math.max(24, Math.ceil(SPRITE_SIZE * Math.max(1, scale)))
        const sprite = document.createElement('canvas')
        sprite.width = resolution
        sprite.height = resolution

        const spriteContext = sprite.getContext('2d')
        if (null === spriteContext) {
            return null
        }

        const pixelScale = resolution / SPRITE_SIZE
        const center = resolution / 2
        spriteContext.shadowColor = palette.flakeShadow
        spriteContext.shadowBlur = 5 * pixelScale
        spriteContext.fillStyle = palette.flake
        spriteContext.beginPath()
        spriteContext.arc(center, center, SPRITE_CORE_RADIUS * pixelScale, 0, Math.PI * 2)
        spriteContext.fill()

        return sprite
    }

    const remapHeights = (previous, count, limit) => {
        const next = new Float32Array(count)
        if (0 === previous.length) {
            return next
        }

        const lastPrevious = previous.length - 1
        for (let i = 0; i < count; i++) {
            const position = 0 === lastPrevious ? 0 : (i * lastPrevious) / (count - 1)
            const left = Math.floor(position)
            const right = Math.min(lastPrevious, left + 1)
            const mix = position - left
            const value = previous[left] * (1 - mix) + previous[right] * mix
            next[i] = clamp(value, 0, limit)
        }

        return next
    }

    const seedHeights = (count) => {
        const base = Math.min(10, maxPile * 0.22)
        const phaseA = Math.random() * Math.PI * 2
        const phaseB = Math.random() * Math.PI * 2
        const seeded = new Float32Array(count)

        for (let i = 0; i < count; i++) {
            const position = count > 1 ? i / (count - 1) : 0.5
            const drift = 0.72
                + 0.2 * Math.sin(position * Math.PI * 3 + phaseA)
                + 0.12 * Math.sin(position * Math.PI * 10 + phaseB)
            seeded[i] = Math.max(1, base * drift)
        }

        return seeded
    }

    const seedSurfaceHeights = (count) => {
        const base = 2.2 + Math.random() * 2.2
        const phaseA = Math.random() * Math.PI * 2
        const phaseB = Math.random() * Math.PI * 2
        const seeded = new Float32Array(count)

        for (let i = 0; i < count; i++) {
            const position = count > 1 ? i / (count - 1) : 0.5
            const drift = 0.65
                + 0.28 * Math.sin(position * Math.PI * 4 + phaseA)
                + 0.12 * Math.sin(position * Math.PI * 13 + phaseB)
            seeded[i] = clamp(base * drift, 0.4, MAX_SURFACE_PILE)
        }

        return seeded
    }

    const createFlake = (initial) => {
        const depth = Math.random()
        const radius = 0.9 + depth * 1.4 + Math.random() * 0.3

        return {
            x: Math.random() * width,
            y: initial
                ? Math.random() * height
                : -radius * 3 - Math.random() * Math.min(height * 0.2, 120),
            depth,
            radius,
            speed: 16 + depth * 34 + Math.random() * 8,
            sway: 4 + depth * 9,
            swayFrequency: 0.6 + Math.random() * 1.1,
            phase: Math.random() * Math.PI * 2,
            alpha: 0.5 + depth * 0.4,
        }
    }

    const resize = () => {
        const previousHeights = heights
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
        context.imageSmoothingEnabled = true
        maxPile = clamp(height * PILE_RATIO, MIN_PILE, MAX_PILE)

        const count = Math.max(2, Math.ceil(width / COLUMN_WIDTH) + 1)
        heights = 0 === previousHeights.length
            ? seedHeights(count)
            : remapHeights(previousHeights, count, maxPile)

        const targetCount = clamp(
            Math.round(width * height * FLAKES_PER_AREA),
            MIN_FLAKES,
            MAX_FLAKES,
        )
        const fresh = 0 === previousHeights.length
        while (flakes.length < targetCount) {
            flakes.push(createFlake(fresh))
        }
        if (flakes.length > targetCount) {
            flakes.length = targetCount
        }
        for (const flake of flakes) {
            if (flake.x < 0 || flake.x > width) {
                flake.x = Math.random() * width
            }
            if (flake.y > height - maxPile) {
                flake.y = -flake.radius * 3 - Math.random() * Math.min(height * 0.2, 120)
            }
        }

        flakeSprite = createFlakeSprite()
    }

    const respawn = (flake) => {
        flake.x = Math.random() * width
        flake.y = -flake.radius * 3 - Math.random() * Math.min(height * 0.2, 120)
    }

    const addToHeights = (values, column, amount, limit) => {
        for (let offset = -SPREAD; offset <= SPREAD; offset++) {
            const target = column + offset
            if (target < 0 || target >= values.length) {
                continue
            }

            values[target] = Math.min(
                limit,
                values[target] + amount * spreadWeights[offset + SPREAD],
            )
        }
    }

    const settleGround = (column, flake) => {
        addToHeights(heights, column, 9 + flake.depth * 9, maxPile)
    }

    const settleSurface = (state, column, flake) => {
        addToHeights(state.heights, column, 6 + flake.depth * 6, MAX_SURFACE_PILE)
    }

    const diffuseHeights = (values, dt) => {
        if (values.length < 3) {
            return
        }

        const factor = Math.min(0.15, dt * 0.55)
        for (let i = 1; i < values.length - 1; i++) {
            values[i] += (values[i - 1] + values[i + 1] - 2 * values[i]) * factor
        }
    }

    const brushHeights = (values, x, dt) => {
        const center = Math.floor(x / COLUMN_WIDTH)
        const radius = Math.ceil(BRUSH_RADIUS / COLUMN_WIDTH)
        const amount = BRUSH_RATE * dt
        let changed = false

        for (let offset = -radius; offset <= radius; offset++) {
            const column = center + offset
            if (column < 0 || column >= values.length || 0 === values[column]) {
                continue
            }

            const distance = Math.abs((column + 0.5) * COLUMN_WIDTH - x)
            if (distance >= BRUSH_RADIUS) {
                continue
            }

            values[column] = Math.max(0, values[column] - amount * (1 - distance / BRUSH_RADIUS))
            changed = true
        }

        return changed
    }

    const brushAtPointer = (dt) => {
        if (null === pointer) {
            return false
        }

        let changed = false
        if (pointer.y >= height - maxPile - 12) {
            changed = brushHeights(heights, pointer.x, dt) || changed
        }
        for (const state of visibleSurfaces) {
            if (pointer.x < state.left - BRUSH_RADIUS || pointer.x > state.left + state.width + BRUSH_RADIUS) {
                continue
            }

            const column = clamp(
                Math.floor((pointer.x - state.left) / COLUMN_WIDTH),
                0,
                state.heights.length - 1,
            )
            const baseline = state.top + state.corners[column]
            if (pointer.y < baseline - MAX_SURFACE_PILE - 10 || pointer.y > baseline + 6) {
                continue
            }

            changed = brushHeights(state.heights, pointer.x - state.left, dt) || changed
        }

        return changed
    }

    const parseCornerRadius = value => {
        const radius = Number.parseFloat(value)

        return Number.isFinite(radius) && radius > 0 ? radius : 0
    }

    const buildCornerOffsets = (count, surfaceWidth, leftRadius, rightRadius) => {
        const offsets = new Float32Array(count)
        const cornerDrop = (distance, radius) => {
            if (distance >= radius || 0 === radius) {
                return 0
            }

            const remaining = radius - distance

            return radius - Math.sqrt(Math.max(0, radius * radius - remaining * remaining))
        }

        for (let i = 0; i < count; i++) {
            const position = Math.min(surfaceWidth, i * COLUMN_WIDTH)
            offsets[i] = Math.max(
                cornerDrop(position, leftRadius),
                cornerDrop(surfaceWidth - position, rightRadius),
            )
        }

        return offsets
    }

    const readCornerRadii = element => {
        const style = window.getComputedStyle(element)

        return [
            parseCornerRadius(style.borderTopLeftRadius),
            parseCornerRadius(style.borderTopRightRadius),
        ]
    }

    const createSurfaceState = (element, rect) => {
        const count = Math.max(2, Math.ceil(rect.width / COLUMN_WIDTH) + 1)
        const [leftRadius, rightRadius] = readCornerRadii(element)
        const clampedLeft = Math.min(rect.width / 2, leftRadius)
        const clampedRight = Math.min(rect.width / 2, rightRadius)

        return {
            element,
            heights: seedSurfaceHeights(count),
            corners: buildCornerOffsets(count, rect.width, clampedLeft, clampedRight),
            left: rect.left,
            top: rect.top,
            width: rect.width,
            leftRadius: clampedLeft,
            rightRadius: clampedRight,
            visible: false,
        }
    }

    const updateSurfaceRects = (refreshShape = false) => {
        visibleSurfaces.length = 0

        for (const state of surfaceStates.values()) {
            if (!state.element.isConnected) {
                state.visible = false
                continue
            }

            const rect = state.element.getBoundingClientRect()
            if (rect.width < SURFACE_MIN_WIDTH || rect.height <= 0) {
                state.visible = false
                continue
            }

            let leftRadius = Math.min(rect.width / 2, state.leftRadius)
            let rightRadius = Math.min(rect.width / 2, state.rightRadius)
            if (refreshShape) {
                const radii = readCornerRadii(state.element)
                leftRadius = Math.min(rect.width / 2, radii[0])
                rightRadius = Math.min(rect.width / 2, radii[1])
            }

            const widthChanged = Math.abs(rect.width - state.width) > 1
            const radiusChanged = Math.abs(leftRadius - state.leftRadius) > 0.5
                || Math.abs(rightRadius - state.rightRadius) > 0.5
            if (widthChanged || radiusChanged) {
                const count = Math.max(2, Math.ceil(rect.width / COLUMN_WIDTH) + 1)
                if (widthChanged) {
                    state.heights = remapHeights(state.heights, count, MAX_SURFACE_PILE)
                }
                state.corners = buildCornerOffsets(count, rect.width, leftRadius, rightRadius)
                state.leftRadius = leftRadius
                state.rightRadius = rightRadius
            }
            state.left = rect.left
            state.top = rect.top
            state.width = rect.width
            state.visible = rect.right > 0
                && rect.left < width
                && rect.bottom > 0
                && rect.top < height

            if (state.visible) {
                visibleSurfaces.push(state)
            }
        }

        rectsDirty = false
    }

    const refreshSurfaces = () => {
        const elements = document.querySelectorAll(SURFACE_SELECTOR)
        const current = new Set(elements)

        for (const element of surfaceStates.keys()) {
            if (!current.has(element)) {
                surfaceStates.delete(element)
            }
        }
        for (const element of elements) {
            if (surfaceStates.has(element)) {
                continue
            }

            const rect = element.getBoundingClientRect()
            if (rect.width < SURFACE_MIN_WIDTH || rect.height <= 0) {
                continue
            }

            surfaceStates.set(element, createSurfaceState(element, rect))
        }

        updateSurfaceRects(true)
        lastSurfaceScan = time
        surfacesNeedScan = false
    }

    const update = (dt) => {
        time += dt
        const wind = Math.sin(time * 0.17) * 11 + Math.sin(time * 0.07 + 1.4) * 5

        for (const flake of flakes) {
            const previousBottom = flake.y + flake.radius
            flake.y += flake.speed * dt
            flake.x += (
                wind * (0.35 + flake.depth * 0.65)
                + Math.cos(time * flake.swayFrequency + flake.phase) * flake.sway
            ) * dt

            if (flake.x < -20) {
                flake.x += width + 40
            } else if (flake.x > width + 20) {
                flake.x -= width + 40
            }

            const bottom = flake.y + flake.radius
            const groundColumn = clamp(
                Math.floor(flake.x / COLUMN_WIDTH),
                0,
                heights.length - 1,
            )
            const groundSurface = height - heights[groundColumn]
            let hit = null
            if (bottom >= groundSurface) {
                hit = { surfaceY: groundSurface, column: groundColumn, surface: null }
            }

            for (const state of visibleSurfaces) {
                if (flake.x < state.left || flake.x > state.left + state.width) {
                    continue
                }

                const column = clamp(
                    Math.floor((flake.x - state.left) / COLUMN_WIDTH),
                    0,
                    state.heights.length - 1,
                )
                const surfaceY = state.top + state.corners[column] - state.heights[column]
                if (surfaceY < 0) {
                    continue
                }
                if (previousBottom <= surfaceY
                    && bottom >= surfaceY
                    && (null === hit || surfaceY < hit.surfaceY)
                ) {
                    hit = { surfaceY, column, surface: state }
                }
            }

            if (null !== hit) {
                if (null === hit.surface) {
                    settleGround(hit.column, flake)
                } else {
                    settleSurface(hit.surface, hit.column, flake)
                }
                respawn(flake)
            }
        }

        diffuseHeights(heights, dt)
        for (const state of visibleSurfaces) {
            diffuseHeights(state.heights, dt)
        }
        brushAtPointer(dt)
    }

    const drawGround = () => {
        const last = heights.length - 1
        let tallest = 0
        for (const value of heights) {
            if (value > tallest) {
                tallest = value
            }
        }
        if (tallest < 0.15) {
            return
        }

        context.beginPath()
        context.moveTo(0, height)
        context.lineTo(0, height - heights[0])
        for (let i = 1; i < last; i++) {
            const x = i * COLUMN_WIDTH
            const y = height - heights[i]
            const nextX = i + 1 === last ? width : (i + 1) * COLUMN_WIDTH
            const nextY = height - heights[i + 1]
            context.quadraticCurveTo(x, y, (x + nextX) / 2, (y + nextY) / 2)
        }
        context.lineTo(width, height - heights[last])
        context.lineTo(width, height)
        context.closePath()

        const gradient = context.createLinearGradient(0, height - tallest, 0, height)
        gradient.addColorStop(0, palette.ground)
        gradient.addColorStop(0.55, palette.ground)
        gradient.addColorStop(1, palette.groundShade)
        context.fillStyle = gradient
        context.fill()
        context.strokeStyle = palette.groundEdge
        context.lineWidth = 1
        context.stroke()
    }

    const drawSurface = (state) => {
        let tallest = 0
        for (const value of state.heights) {
            if (value > tallest) {
                tallest = value
            }
        }
        if (tallest < 0.2) {
            return
        }

        const last = state.heights.length - 1
        const left = state.left
        const right = left + state.width
        const top = state.top
        const corners = state.corners
        let highest = top
        let lowest = top
        for (let i = 0; i <= last; i++) {
            const baseline = top + corners[i]
            if (baseline > lowest) {
                lowest = baseline
            }
            const surface = baseline - state.heights[i]
            if (surface < highest) {
                highest = surface
            }
        }

        context.beginPath()
        context.moveTo(left, top + corners[0])
        context.lineTo(left, top + corners[0] - state.heights[0])
        for (let i = 1; i < last; i++) {
            const x = left + i * COLUMN_WIDTH
            const y = top + corners[i] - state.heights[i]
            const nextX = i + 1 === last ? right : left + (i + 1) * COLUMN_WIDTH
            const nextY = top + corners[i + 1] - state.heights[i + 1]
            context.quadraticCurveTo(x, y, (x + nextX) / 2, (y + nextY) / 2)
        }
        context.lineTo(right, top + corners[last] - state.heights[last])
        context.lineTo(right, top + corners[last])
        for (let i = last - 1; i >= 1; i--) {
            const x = left + i * COLUMN_WIDTH
            const y = top + corners[i]
            const nextX = 1 === i ? left : left + (i - 1) * COLUMN_WIDTH
            const nextY = top + corners[i - 1]
            context.quadraticCurveTo(x, y, (x + nextX) / 2, (y + nextY) / 2)
        }
        context.lineTo(left, top + corners[0])
        context.closePath()

        const gradient = context.createLinearGradient(0, highest, 0, lowest)
        gradient.addColorStop(0, palette.ground)
        gradient.addColorStop(0.55, palette.ground)
        gradient.addColorStop(1, palette.groundShade)
        context.fillStyle = gradient
        context.fill()
        context.strokeStyle = palette.groundEdge
        context.lineWidth = 1
        context.stroke()
    }

    const drawFlakes = () => {
        if (null === flakeSprite) {
            return
        }

        for (const flake of flakes) {
            if (flake.y < -20 || flake.y > height + 20) {
                continue
            }

            const size = flake.radius * (SPRITE_SIZE / SPRITE_CORE_RADIUS)
            context.globalAlpha = flake.alpha
            context.drawImage(
                flakeSprite,
                flake.x - size / 2,
                flake.y - size / 2,
                size,
                size,
            )
        }
        context.globalAlpha = 1
    }

    const render = () => {
        context.clearRect(0, 0, width, height)
        drawGround()
        for (const state of visibleSurfaces) {
            drawSurface(state)
        }
        if (!reducedMotion) {
            drawFlakes()
        }
    }

    const tick = (now) => {
        frameId = window.requestAnimationFrame(tick)
        if (0 !== frameCap && now - lastFrame < frameCap) {
            return
        }

        const dt = Math.min((now - lastFrame) / 1000, 0.1)
        lastFrame = now
        if (resizeDirty) {
            resize()
            resizeDirty = false
            surfacesNeedScan = true
        }
        if (surfacesNeedScan) {
            refreshSurfaces()
        } else if (rectsDirty) {
            updateSurfaceRects()
        } else if (time - lastSurfaceScan >= SURFACE_SCAN_SECONDS) {
            refreshSurfaces()
        }

        const renderStarted = window.performance.now()
        positionCanvas()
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
            pointer = null
            stop()
            return
        }

        if (resizeDirty) {
            resize()
            resizeDirty = false
            surfacesNeedScan = true
        }
        if (paletteDirty) {
            applyPalette()
            paletteDirty = false
        }
        if (surfacesNeedScan) {
            refreshSurfaces()
        } else if (rectsDirty) {
            updateSurfaceRects()
        }

        positionCanvas()
        render()
        if (shouldAnimate()) {
            start()
        } else {
            stop()
        }
    }

    const onFocus = () => {
        focused = true
        pointer = null
        surfacesNeedScan = true
        sync()
    }

    const onBlur = () => {
        focused = false
        pointer = null
        sync()
    }

    const onVisibilityChange = () => {
        focused = 'visible' === document.visibilityState && document.hasFocus()
        if ('visible' === document.visibilityState) {
            surfacesNeedScan = true
        } else {
            pointer = null
        }
        sync()
    }

    const onThemeChange = () => {
        paletteDirty = true
        surfacesNeedScan = true
        if (!isPageActive()) {
            return
        }

        applyPalette()
        paletteDirty = false
        refreshSurfaces()
        render()
    }

    const onMotionChange = (event) => {
        reducedMotion = event.matches
        sync()
    }

    const onResize = () => {
        resizeDirty = true
        surfacesNeedScan = true
        if (isPageActive()) {
            sync()
        }
    }

    const onScroll = () => {
        if (!isPageActive()) {
            return
        }

        positionCanvas()
        rectsDirty = true
        if (reducedMotion) {
            updateSurfaceRects()
            render()
        }
    }

    const onPageChanged = () => {
        surfacesNeedScan = true
        if (reducedMotion && isPageActive()) {
            sync()
        }
    }

    const onPointer = (event) => {
        if (!isPageActive()) {
            return
        }

        pointer = { x: event.clientX, y: event.clientY }
        if (reducedMotion && brushAtPointer(0.08)) {
            render()
        }
    }

    const onPointerOut = (event) => {
        if (null === event.relatedTarget) {
            pointer = null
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
        window.removeEventListener('scroll', onScroll)
        window.removeEventListener('pointermove', onPointer)
        window.removeEventListener('pointerdown', onPointer)
        document.removeEventListener('pointerout', onPointerOut)
        document.removeEventListener('turbo:load', onPageChanged)
        document.removeEventListener('turbo:render', onPageChanged)
        document.removeEventListener('turbo:frame-render', onPageChanged)
        motionQuery.removeEventListener('change', onMotionChange)
        cosmeticsObserver.disconnect()
        surfaceStates.clear()
        visibleSurfaces.length = 0
        if (window.gewisSnow === api) {
            delete window.gewisSnow
        }
    }
    api = { destroy }

    window.addEventListener('focus', onFocus)
    window.addEventListener('blur', onBlur)
    document.addEventListener('visibilitychange', onVisibilityChange)
    window.addEventListener('gewis:themechange', onThemeChange)
    window.addEventListener('resize', onResize)
    window.addEventListener('scroll', onScroll, { passive: true })
    window.addEventListener('pointermove', onPointer, { passive: true })
    window.addEventListener('pointerdown', onPointer, { passive: true })
    document.addEventListener('pointerout', onPointerOut)
    document.addEventListener('turbo:load', onPageChanged)
    document.addEventListener('turbo:render', onPageChanged)
    document.addEventListener('turbo:frame-render', onPageChanged)
    motionQuery.addEventListener('change', onMotionChange)
    cosmeticsObserver.observe(document.documentElement, {
        attributes: true,
        attributeFilter: ['data-cosmetics'],
    })
    window.gewisSnow = api
    sync()
})()
