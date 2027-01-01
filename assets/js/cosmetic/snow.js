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
    const SPREAD = 4
    const SPREAD_SIGMA = 1.8
    const SURFACE_MIN_WIDTH = 80
    const SURFACE_OVERLAP = 5
    const SURFACE_OVERLAP_START = 5
    const SURFACE_OVERLAP_RAMP = 10
    const SURFACE_EDGE_FLOOR = 0.4
    const SURFACE_END = 5
    const SURFACE_GAP = 2
    const MOBILE_BREAKPOINT = 768
    const STORM_MIN_GAP = 22
    const STORM_MAX_GAP = 48
    const STORM_MIN_DURATION = 4
    const STORM_MAX_DURATION = 8
    const STORM_RAMP_SECONDS = 1.5
    const DESKTOP_LAYOUT = {
        groundRatio: 0.075,
        minGroundPile: 24,
        maxGroundPile: 80,
        groundFloor: 0.28,
        surfacePile: 26,
        surfaceFloor: 0.28,
        edgeBoost: 1.7,
        edgeWidthRatio: 0.24,
        edgeWidthMin: 140,
        edgeWidthMax: 280,
        panelTaper: 32,
        flakeDensity: 1 / 16_000,
        minFlakes: 32,
        maxFlakes: 110,
        stormFactor: 1.4,
    }
    const MOBILE_LAYOUT = {
        groundRatio: 0.06,
        minGroundPile: 18,
        maxGroundPile: 54,
        groundFloor: 0.32,
        surfacePile: 18,
        surfaceFloor: 0.32,
        edgeBoost: 1.4,
        edgeWidthRatio: 0.3,
        edgeWidthMin: 80,
        edgeWidthMax: 140,
        panelTaper: 22,
        flakeDensity: 1 / 13_000,
        minFlakes: 20,
        maxFlakes: 52,
        stormFactor: 1.5,
    }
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
    let groundCaps = new Float32Array(0)
    let layout = DESKTOP_LAYOUT
    let maxPile = DESKTOP_LAYOUT.minGroundPile
    let groundReach = maxPile
    let baseFlakeCount = 0
    let storm = 0
    let stormStartedAt = -1
    let stormEndsAt = 0
    let nextStormAt = 14 + Math.random() * 18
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
    let groundVisible = false
    let pointer = null
    const surfaceStates = new Map()
    const visibleSurfaces = []

    const clamp = (value, min, max) => Math.min(max, Math.max(min, value))
    const randomBetween = (min, max) => min + Math.random() * (max - min)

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

    const createCaps = (count, maximum, span, options = {}) => {
        const {
            floor = 0.28,
            edgeBoost = 1,
            edgeWidth = 0,
            edgeTaper = 0,
        } = options
        const caps = new Float32Array(count)
        const phaseA = Math.random() * Math.PI * 2
        const phaseB = Math.random() * Math.PI * 2
        const phaseC = Math.random() * Math.PI * 2

        for (let i = 0; i < count; i++) {
            const position = count > 1 ? i / (count - 1) : 0.5
            const wave = 0.56
                + 0.24 * Math.sin(position * Math.PI * 3.2 + phaseA)
                + 0.14 * Math.sin(position * Math.PI * 8.7 + phaseB)
                + 0.1 * Math.sin(position * Math.PI * 15.3 + phaseC)
            const normalized = clamp((wave - 0.14) / 0.86, 0, 1)
            let factor = floor + (1 - floor) * normalized

            const x = Math.min(span, i * COLUMN_WIDTH)
            const edgeDistance = Math.max(0, Math.min(x, span - x))
            if (edgeWidth > 0 && edgeBoost > 1) {
                const edge = 1 - clamp(edgeDistance / edgeWidth, 0, 1)
                factor *= 1 + (edgeBoost - 1) * edge * edge
            }
            if (edgeTaper > 0) {
                const taper = clamp(edgeDistance / edgeTaper, 0, 1)
                const rounded = taper * taper * (3 - 2 * taper)
                factor *= SURFACE_EDGE_FLOOR + (1 - SURFACE_EDGE_FLOOR) * rounded
            }
            caps[i] = maximum * factor
        }

        return caps
    }

    const remapHeights = (previous, count, caps) => {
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
            next[i] = clamp(value, 0, caps[i])
        }

        return next
    }

    const seedHeights = (count, caps) => {
        const base = Math.min(10, maxPile * 0.22)
        const phaseA = Math.random() * Math.PI * 2
        const phaseB = Math.random() * Math.PI * 2
        const seeded = new Float32Array(count)

        for (let i = 0; i < count; i++) {
            const position = count > 1 ? i / (count - 1) : 0.5
            const drift = 0.72
                + 0.2 * Math.sin(position * Math.PI * 3 + phaseA)
                + 0.12 * Math.sin(position * Math.PI * 10 + phaseB)
            seeded[i] = Math.min(caps[i], Math.max(1, base * drift))
        }

        return seeded
    }

    const seedSurfaceHeights = (count, caps) => {
        const base = 2.2 + Math.random() * 2.2
        const phaseA = Math.random() * Math.PI * 2
        const phaseB = Math.random() * Math.PI * 2
        const seeded = new Float32Array(count)

        for (let i = 0; i < count; i++) {
            const position = count > 1 ? i / (count - 1) : 0.5
            const drift = 0.65
                + 0.28 * Math.sin(position * Math.PI * 4 + phaseA)
                + 0.12 * Math.sin(position * Math.PI * 13 + phaseB)
            seeded[i] = clamp(base * drift, 0.4, caps[i])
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
        layout = width < MOBILE_BREAKPOINT ? MOBILE_LAYOUT : DESKTOP_LAYOUT
        maxPile = clamp(height * layout.groundRatio, layout.minGroundPile, layout.maxGroundPile)

        const count = Math.max(2, Math.ceil(width / COLUMN_WIDTH) + 1)
        groundCaps = createCaps(count, maxPile, width, {
            floor: layout.groundFloor,
            edgeBoost: layout.edgeBoost,
            edgeWidth: Math.min(
                layout.edgeWidthMax,
                Math.max(layout.edgeWidthMin, width * layout.edgeWidthRatio),
            ),
        })
        groundReach = 0
        for (const cap of groundCaps) {
            if (cap > groundReach) {
                groundReach = cap
            }
        }
        heights = 0 === previousHeights.length
            ? seedHeights(count, groundCaps)
            : remapHeights(previousHeights, count, groundCaps)

        baseFlakeCount = clamp(
            Math.round(width * height * layout.flakeDensity),
            layout.minFlakes,
            layout.maxFlakes,
        )
        const targetCount = baseFlakeCount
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
            if (flake.y > height - groundReach) {
                flake.y = -flake.radius * 3 - Math.random() * Math.min(height * 0.2, 120)
            }
        }

        flakeSprite = createFlakeSprite()
    }

    const respawn = (flake) => {
        flake.x = Math.random() * width
        flake.y = -flake.radius * 3 - Math.random() * Math.min(height * 0.2, 120)
    }

    const addToHeights = (values, column, amount, caps, ceilings = null) => {
        for (let offset = -SPREAD; offset <= SPREAD; offset++) {
            const target = column + offset
            if (target < 0 || target >= values.length) {
                continue
            }

            const limit = null === ceilings
                ? caps[target]
                : Math.min(caps[target], ceilings[target])
            values[target] = Math.min(
                limit,
                values[target] + amount * spreadWeights[offset + SPREAD],
            )
        }
    }

    const settleGround = (column, flake) => {
        addToHeights(heights, column, 9 + flake.depth * 9, groundCaps)
    }

    const settleSurface = (state, column, flake) => {
        addToHeights(state.heights, column, 6 + flake.depth * 6, state.caps, state.ceilings)
    }

    const diffuseHeights = (values, dt, caps, ceilings = null) => {
        if (values.length < 3) {
            return
        }

        const factor = Math.min(0.03, dt * 0.12)
        for (let i = 1; i < values.length - 1; i++) {
            const limit = null === ceilings
                ? caps[i]
                : Math.min(caps[i], ceilings[i])
            values[i] = Math.min(
                limit,
                values[i] + (values[i - 1] + values[i + 1] - 2 * values[i]) * factor,
            )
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
        if (pointer.y >= height - groundReach - 12) {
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
            const baseline = state.top + state.corners[column] + SURFACE_OVERLAP
            if (pointer.y < baseline - layout.surfacePile - 10 || pointer.y > baseline + 6) {
                continue
            }

            changed = brushHeights(state.heights, pointer.x - state.left, dt) || changed
        }

        return changed
    }

    const surfaceTaper = surfaceWidth => Math.min(layout.panelTaper, surfaceWidth * 0.18)

    const surfaceOverlap = (state, column) => {
        const t = clamp(
            (state.heights[column] - SURFACE_OVERLAP_START) / SURFACE_OVERLAP_RAMP,
            0,
            1,
        )

        return SURFACE_OVERLAP * t * t * (3 - 2 * t)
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
        const caps = createCaps(count, layout.surfacePile, rect.width, {
            floor: layout.surfaceFloor,
            edgeTaper: surfaceTaper(rect.width),
        })

        return {
            element,
            heights: seedSurfaceHeights(count, caps),
            caps,
            ceilings: new Float32Array(count).fill(Number.POSITIVE_INFINITY),
            corners: buildCornerOffsets(count, rect.width, clampedLeft, clampedRight),
            left: rect.left,
            top: rect.top,
            right: rect.right,
            bottom: rect.bottom,
            width: rect.width,
            leftRadius: clampedLeft,
            rightRadius: clampedRight,
            visible: false,
        }
    }

    const updateCeilings = () => {
        for (const state of visibleSurfaces) {
            state.ceilings.fill(Number.POSITIVE_INFINITY)
        }

        for (const state of visibleSurfaces) {
            for (const other of visibleSurfaces) {
                if (other === state || other.top >= state.top) {
                    continue
                }

                const overlapLeft = Math.max(state.left, other.left)
                const overlapRight = Math.min(state.right, other.right)
                if (overlapRight <= overlapLeft) {
                    continue
                }

                const first = clamp(
                    Math.floor((overlapLeft - state.left) / COLUMN_WIDTH),
                    0,
                    state.ceilings.length - 1,
                )
                const lastColumn = clamp(
                    Math.ceil((overlapRight - state.left) / COLUMN_WIDTH),
                    0,
                    state.ceilings.length - 1,
                )
                for (let i = first; i <= lastColumn; i++) {
                    const clearHeight = Math.max(
                        0,
                        state.top + state.corners[i] - other.bottom - SURFACE_GAP,
                    )
                    if (clearHeight < state.ceilings[i]) {
                        state.ceilings[i] = clearHeight
                    }
                }
            }
        }

        for (const state of visibleSurfaces) {
            for (let i = 0; i < state.heights.length; i++) {
                state.heights[i] = Math.min(state.heights[i], state.caps[i], state.ceilings[i])
            }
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
                    state.caps = createCaps(count, layout.surfacePile, rect.width, {
                        floor: layout.surfaceFloor,
                        edgeTaper: surfaceTaper(rect.width),
                    })
                    state.ceilings = new Float32Array(count).fill(Number.POSITIVE_INFINITY)
                    state.heights = remapHeights(state.heights, count, state.caps)
                }
                state.corners = buildCornerOffsets(count, rect.width, leftRadius, rightRadius)
                state.leftRadius = leftRadius
                state.rightRadius = rightRadius
            }
            state.left = rect.left
            state.top = rect.top
            state.right = rect.right
            state.bottom = rect.bottom
            state.width = rect.width
            state.visible = rect.right > 0
                && rect.left < width
                && rect.bottom > 0
                && rect.top < height

            if (state.visible) {
                visibleSurfaces.push(state)
            }
        }

        updateCeilings()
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

    const updateStorm = () => {
        if (stormStartedAt >= 0) {
            if (time >= stormEndsAt) {
                stormStartedAt = -1
                storm = 0
                nextStormAt = time + randomBetween(STORM_MIN_GAP, STORM_MAX_GAP)
            } else {
                const rampIn = clamp((time - stormStartedAt) / STORM_RAMP_SECONDS, 0, 1)
                const rampOut = clamp((stormEndsAt - time) / STORM_RAMP_SECONDS, 0, 1)
                storm = Math.min(rampIn, rampOut)
            }
        } else if (time >= nextStormAt) {
            stormStartedAt = time
            stormEndsAt = time + randomBetween(STORM_MIN_DURATION, STORM_MAX_DURATION)
            storm = 0
        }

        const targetCount = Math.min(
            layout.maxFlakes * 2,
            baseFlakeCount + Math.round(storm * baseFlakeCount * layout.stormFactor),
        )
        while (flakes.length < targetCount) {
            flakes.push(createFlake(false))
        }
        if (flakes.length > targetCount) {
            flakes.length = targetCount
        }
    }

    const update = (dt) => {
        time += dt
        updateStorm()
        const stormWind = storm * (14 + Math.sin(time * 0.9) * 18)
        const wind = Math.sin(time * 0.17) * 11
            + Math.sin(time * 0.07 + 1.4) * 5
            + stormWind
        const fallSpeed = 1 + storm * 0.55

        for (const flake of flakes) {
            const previousBottom = flake.y + flake.radius
            flake.y += flake.speed * fallSpeed * dt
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
                const limit = Math.min(state.caps[column], state.ceilings[column])
                if (state.heights[column] >= limit - 0.05) {
                    continue
                }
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

        diffuseHeights(heights, dt, groundCaps)
        for (const state of visibleSurfaces) {
            diffuseHeights(state.heights, dt, state.caps, state.ceilings)
        }
        brushAtPointer(dt)
    }

    const setGroundVisible = (visible) => {
        if (groundVisible === visible) {
            return
        }

        groundVisible = visible
        canvas.classList.toggle('gewis-snow--ground', visible)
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
            setGroundVisible(false)
            return
        }
        setGroundVisible(true)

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
        const right = state.right
        const top = state.top
        const corners = state.corners
        const surfaceAt = i => top + corners[i] - state.heights[i]
        const baselineAt = i => top + corners[i] + surfaceOverlap(state, i)
        let highest = surfaceAt(0)
        let lowest = baselineAt(0)
        for (let i = 0; i <= last; i++) {
            const surface = surfaceAt(i)
            const baseline = baselineAt(i)
            if (surface < highest) {
                highest = surface
            }
            if (baseline > lowest) {
                lowest = baseline
            }
        }

        context.beginPath()
        context.moveTo(left, baselineAt(0))
        context.quadraticCurveTo(
            left - SURFACE_END,
            (baselineAt(0) + surfaceAt(0)) / 2,
            left,
            surfaceAt(0),
        )
        for (let i = 1; i < last; i++) {
            const x = left + i * COLUMN_WIDTH
            const y = surfaceAt(i)
            const nextX = i + 1 === last ? right : left + (i + 1) * COLUMN_WIDTH
            const nextY = surfaceAt(i + 1)
            context.quadraticCurveTo(x, y, (x + nextX) / 2, (y + nextY) / 2)
        }
        context.lineTo(right, surfaceAt(last))
        context.quadraticCurveTo(
            right + SURFACE_END,
            (surfaceAt(last) + baselineAt(last)) / 2,
            right,
            baselineAt(last),
        )
        for (let i = last - 1; i >= 1; i--) {
            const x = left + i * COLUMN_WIDTH
            const y = baselineAt(i)
            const nextX = 1 === i ? left : left + (i - 1) * COLUMN_WIDTH
            const nextY = baselineAt(i - 1)
            context.quadraticCurveTo(x, y, (x + nextX) / 2, (y + nextY) / 2)
        }
        context.lineTo(left, baselineAt(0))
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
        for (const state of visibleSurfaces) {
            drawSurface(state)
        }
        drawGround()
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
    const resizeObserver = new ResizeObserver(onResize)
    let api = null

    const destroy = () => {
        stop()
        window.removeEventListener('focus', onFocus)
        window.removeEventListener('blur', onBlur)
        document.removeEventListener('visibilitychange', onVisibilityChange)
        window.removeEventListener('gewis:themechange', onThemeChange)
        window.removeEventListener('resize', onResize)
        resizeObserver.disconnect()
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
    resizeObserver.observe(canvas)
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
