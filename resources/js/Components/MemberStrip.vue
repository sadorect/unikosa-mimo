<script setup>
// A horizontal strip of member cards that drifts slowly by itself and answers
// to the person using it:
//   - hover, focus, touch or drag pauses the drift (it resumes a moment later)
//   - swipe on touch, drag with the mouse (it coasts on release), or trackpad
//   - the scrollbar is hidden; two side buttons appear on hover. Resting the
//     pointer on a button scrolls that way, clicking it jumps about two cards.
// With four or more members the cards repeat so the strip never runs out.
import { Link } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps({
    members: { type: Array, default: () => [] },
    /** member => URL of their profile */
    hrefFor: { type: Function, required: true },
});

const LOOP_FROM = 4;
const COPIES = 3; // one to scroll through, one either side to scroll into
const AUTO_SPEED = 24; // px per second: slow on purpose
const EDGE_SPEED = 300; // px per second while the pointer rests on a side button
const EDGE_RAMP = 350; // ms to reach full speed, so it eases in
const RESUME_AFTER = 1500; // ms of calm before the drift starts again
const DRAG_THRESHOLD = 5; // px of movement before a press counts as a drag

const gradients = [
    'from-amber-400 to-orange-500', 'from-sky-400 to-indigo-500', 'from-emerald-400 to-teal-500',
    'from-rose-400 to-pink-500', 'from-violet-400 to-purple-500', 'from-cyan-400 to-blue-500',
];
const gradientFor = (id) => gradients[id % gradients.length];

const loop = computed(() => props.members.length >= LOOP_FROM);
const items = computed(() => {
    const copies = loop.value ? COPIES : 1;

    return Array.from({ length: copies }, (_, copy) => props.members.map((member) => ({ member, copy }))).flat();
});

const track = ref(null);
const canScroll = ref(false);

let pos = 0; // the true scroll position; scrollLeft only ever shows its whole pixels
let copyWidth = 0; // distance from one copy of the list to the next
let lastApplied = 0;
let raf = 0;
let last = 0;
let resumeAt = 0;
let hovering = false;
let focused = false;
let touching = false;
let pressed = false;
let dragging = false;
let suppressClick = false;
let edgeDir = 0;
let edgeSince = 0;
let anim = null; // a click on a side button: { from, to, start, duration }
let velocity = 0; // px/s, from a mouse drag, decays after release
let settleTimer = 0;
let resizeObserver = null;

const reducedMotion = () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false;
const calm = () => { resumeAt = performance.now() + RESUME_AFTER; };

function measure() {
    const el = track.value;
    if (!el) {
        return;
    }

    const cards = el.querySelectorAll('[data-card]');
    const n = props.members.length;

    copyWidth = loop.value && cards.length > n ? cards[n].offsetLeft - cards[0].offsetLeft : 0;
    canScroll.value = el.scrollWidth > el.clientWidth + 1;
}

/** Keeps pos inside the middle copy (loop) or the strip (no loop). Returns how far it moved pos. */
function normalise() {
    const el = track.value;
    const before = pos;

    if (loop.value && copyWidth > 0) {
        while (pos < copyWidth) pos += copyWidth;
        while (pos >= copyWidth * 2) pos -= copyWidth;
    } else if (el) {
        pos = Math.min(Math.max(pos, 0), Math.max(0, el.scrollWidth - el.clientWidth));
    }

    return pos - before;
}

function apply() {
    const el = track.value;
    if (el) {
        el.scrollLeft = pos;
        lastApplied = el.scrollLeft;
    }
}

function move(delta) {
    pos += delta;
    normalise();
    apply();
}

const easeOut = (t) => 1 - Math.pow(1 - t, 3);

function frame(now) {
    const dt = Math.min(64, now - last) / 1000;
    last = now;

    if (track.value) {
        if (anim) {
            const t = anim.duration === 0 ? 1 : Math.min(1, (now - anim.start) / anim.duration);
            const target = anim.from + (anim.to - anim.from) * easeOut(t);
            pos = target;
            const shift = normalise();
            anim.from += shift;
            anim.to += shift;
            apply();
            if (t >= 1) {
                anim = null;
                calm();
            }
        } else if (edgeDir !== 0) {
            const ramp = Math.min(1, (now - edgeSince) / EDGE_RAMP);
            move(edgeDir * EDGE_SPEED * (0.15 + 0.85 * ramp) * dt);
        } else if (Math.abs(velocity) > 8 && !pressed) {
            move(velocity * dt);
            velocity *= Math.exp(-dt * 4);
        } else if (loop.value && !reducedMotion() && !hovering && !focused && !touching && !pressed && now >= resumeAt) {
            move(AUTO_SPEED * dt);
        }
    }

    raf = requestAnimationFrame(frame);
}

// ── things the person does ───────────────────────────────────────────────

/** A scroll we did not cause: a swipe, trackpad, keyboard or scrollbar-less wheel. Adopt it. */
function onScroll() {
    const el = track.value;
    if (!el || Math.abs(el.scrollLeft - lastApplied) <= 1.5) {
        return;
    }

    pos = el.scrollLeft;
    anim = null;
    velocity = 0;
    calm();

    // Once the scrolling has stopped, slip back to the middle copy: it looks identical.
    clearTimeout(settleTimer);
    settleTimer = setTimeout(() => {
        if (!touching && !pressed) {
            normalise();
            apply();
        }
    }, 160);
}

const isMouse = (event) => event.pointerType === 'mouse';

function onEnter(event) {
    if (isMouse(event)) hovering = true;
}

function onLeave(event) {
    if (isMouse(event)) {
        hovering = false;
        edgeDir = 0;
        calm();
    }
}

let dragStartX = 0;
let dragStartPos = 0;
let samples = [];

function onPointerDown(event) {
    if (!isMouse(event) || event.button !== 0) {
        return;
    }

    pressed = true;
    dragging = false;
    anim = null;
    velocity = 0;
    dragStartX = event.clientX;
    dragStartPos = track.value.scrollLeft;
    pos = dragStartPos;
    samples = [{ x: event.clientX, t: performance.now() }];
}

function onPointerMove(event) {
    if (!pressed || !isMouse(event)) {
        return;
    }

    const dx = event.clientX - dragStartX;

    if (!dragging && Math.abs(dx) > DRAG_THRESHOLD) {
        dragging = true;
        // Capture only now, so a plain click still reaches the card underneath.
        track.value.setPointerCapture?.(event.pointerId);
    }

    if (dragging) {
        pos = dragStartPos - dx;
        dragStartPos += normalise();
        apply();

        samples.push({ x: event.clientX, t: performance.now() });
        samples = samples.filter((s) => s.t > performance.now() - 100);
    }
}

function onPointerUp(event) {
    if (!pressed) {
        return;
    }

    pressed = false;

    if (dragging) {
        suppressClick = true;
        setTimeout(() => { suppressClick = false; }, 0);

        // Coast on at the speed the pointer was moving when it was let go.
        const a = samples[0];
        const b = samples[samples.length - 1];
        velocity = a && b && b.t > a.t ? -((b.x - a.x) / (b.t - a.t)) * 1000 : 0;
        track.value.releasePointerCapture?.(event.pointerId);
    }

    dragging = false;
    calm();
}

/** A drag must not open the card the pointer happened to end on. */
function onClickCapture(event) {
    if (suppressClick) {
        event.preventDefault();
        event.stopPropagation();
    }
}

const onTouchStart = () => { touching = true; anim = null; velocity = 0; };
const onTouchEnd = () => { touching = false; calm(); };
const onFocusIn = () => { focused = true; };
const onFocusOut = () => { focused = false; calm(); };

// ── side buttons ─────────────────────────────────────────────────────────

function startEdge(event, dir) {
    if (!isMouse(event)) {
        return;
    }

    edgeDir = dir;
    edgeSince = performance.now();
    velocity = 0;
}

const stopEdge = () => { edgeDir = 0; };

function jump(dir) {
    const el = track.value;
    const card = el?.querySelector('[data-card]');
    if (!card) {
        return;
    }

    const step = (card.offsetWidth + 16) * 2;

    velocity = 0;
    anim = { from: pos, to: pos + dir * step, start: performance.now(), duration: reducedMotion() ? 0 : 450 };
}

onMounted(async () => {
    await nextTick();
    measure();

    if (loop.value && copyWidth > 0) {
        pos = copyWidth;
        apply();
    }

    calm();
    last = performance.now();
    raf = requestAnimationFrame(frame);

    resizeObserver = new ResizeObserver(() => {
        const was = copyWidth;
        measure();
        if (was > 0 && copyWidth > 0) {
            pos = (pos / was) * copyWidth;
            normalise();
            apply();
        }
    });
    resizeObserver.observe(track.value);

    // A release outside the strip must still end the press.
    window.addEventListener('pointerup', onPointerUp);
    window.addEventListener('pointercancel', onPointerUp);
});

onBeforeUnmount(() => {
    cancelAnimationFrame(raf);
    clearTimeout(settleTimer);
    resizeObserver?.disconnect();
    window.removeEventListener('pointerup', onPointerUp);
    window.removeEventListener('pointercancel', onPointerUp);
});
</script>

<template>
    <div class="strip group relative" role="region" aria-label="Similar members"
        @pointerenter="onEnter" @pointerleave="onLeave"
        @focusin="onFocusIn" @focusout="onFocusOut">
        <div ref="track"
            class="strip-track flex gap-4 overflow-x-auto py-1 cursor-grab active:cursor-grabbing select-none"
            @scroll.passive="onScroll"
            @pointerdown="onPointerDown" @pointermove="onPointerMove"
            @click.capture="onClickCapture"
            @touchstart.passive="onTouchStart" @touchend.passive="onTouchEnd" @touchcancel.passive="onTouchEnd">
            <Link v-for="({ member: rel, copy }, index) in items" :key="`${copy}-${rel.id}`"
                :href="hrefFor(rel)" data-card draggable="false"
                :aria-hidden="copy > 0 ? 'true' : undefined" :tabindex="copy > 0 ? -1 : undefined"
                class="group/card shrink-0 w-52 bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-4 hover:shadow-lg hover:border-accent-300 dark:hover:border-accent-700 hover:-translate-y-0.5 transition-all duration-200">
                <div class="flex items-center gap-3">
                    <div class="relative shrink-0">
                        <img v-if="rel.avatar" :src="rel.avatar" :alt="rel.name" draggable="false"
                            class="w-12 h-12 rounded-full object-cover ring-2 ring-white dark:ring-gray-800 shadow-sm" />
                        <div v-else :class="['w-12 h-12 rounded-full bg-gradient-to-br flex items-center justify-center text-white font-bold ring-2 ring-white dark:ring-gray-800 shadow-sm', gradientFor(rel.id)]">
                            {{ rel.name.charAt(0) }}
                        </div>
                        <span v-if="rel.account_claimed" title="Verified member"
                            class="absolute -bottom-0.5 -right-0.5 w-4 h-4 bg-accent-500 rounded-full flex items-center justify-center ring-2 ring-white dark:ring-gray-800">
                            <svg class="w-2.5 h-2.5 text-white" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M16.704 4.153a.75.75 0 01.143 1.052l-8 10.5a.75.75 0 01-1.127.075l-4.5-4.5a.75.75 0 011.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 011.05-.143z" clip-rule="evenodd" /></svg>
                        </span>
                    </div>
                    <div class="min-w-0">
                        <div class="font-semibold text-sm text-gray-900 dark:text-gray-100 truncate">{{ rel.name }}</div>
                        <div class="text-xs text-gray-500 dark:text-gray-400 truncate">{{ rel.profession || 'Alumni' }}</div>
                    </div>
                </div>
                <div class="mt-3 flex flex-wrap gap-1">
                    <span v-if="rel.graduating_set" class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-medium bg-accent-50 text-accent-700 dark:bg-accent-900/20 dark:text-accent-300 truncate max-w-full">
                        {{ rel.graduating_set.name }}
                    </span>
                    <span v-if="rel.chapter" class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-medium bg-blue-50 text-blue-700 dark:bg-blue-900/20 dark:text-blue-300 truncate max-w-full">
                        {{ rel.chapter.name }}
                    </span>
                </div>
            </Link>
        </div>

        <template v-if="canScroll">
            <!-- soft fades so cards slide under the buttons instead of being cut off -->
            <div class="strip-fade pointer-events-none absolute inset-y-0 left-0 w-16 bg-gradient-to-r from-gray-100 dark:from-gray-900 to-transparent opacity-0 transition-opacity duration-200 group-hover:opacity-100"></div>
            <div class="strip-fade pointer-events-none absolute inset-y-0 right-0 w-16 bg-gradient-to-l from-gray-100 dark:from-gray-900 to-transparent opacity-0 transition-opacity duration-200 group-hover:opacity-100"></div>

            <button type="button" aria-label="Scroll left" class="strip-btn left-2 bg-white/90 text-gray-700 shadow-lg ring-1 ring-black/10 backdrop-blur hover:bg-accent-500 hover:text-white dark:bg-gray-800/90 dark:text-gray-200 dark:ring-white/15 dark:hover:bg-accent-500 dark:hover:text-white"
                @pointerenter="startEdge($event, -1)" @pointerleave="stopEdge" @click="jump(-1)">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7" /></svg>
            </button>
            <button type="button" aria-label="Scroll right" class="strip-btn right-2 bg-white/90 text-gray-700 shadow-lg ring-1 ring-black/10 backdrop-blur hover:bg-accent-500 hover:text-white dark:bg-gray-800/90 dark:text-gray-200 dark:ring-white/15 dark:hover:bg-accent-500 dark:hover:text-white"
                @pointerenter="startEdge($event, 1)" @pointerleave="stopEdge" @click="jump(1)">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" /></svg>
            </button>
        </template>
    </div>
</template>

<style scoped>
/* No scrollbar: the side buttons, swipe and drag do the work. */
.strip-track {
    scrollbar-width: none;
    -ms-overflow-style: none;
    overscroll-behavior-x: contain;
}
.strip-track::-webkit-scrollbar {
    display: none;
}

.strip-btn {
    position: absolute;
    top: 50%;
    z-index: 10;
    display: flex;
    height: 2.5rem;
    width: 2.5rem;
    align-items: center;
    justify-content: center;
    border-radius: 9999px;
    opacity: 0;
    transform: translateY(-50%) scale(0.85);
    transition: opacity 0.2s, transform 0.2s, background-color 0.2s, color 0.2s;
}
.strip:hover .strip-btn,
.strip-btn:focus-visible {
    opacity: 1;
    transform: translateY(-50%) scale(1);
}
.strip-btn:hover {
    transform: translateY(-50%) scale(1.12);
}
.strip-btn:active {
    transform: translateY(-50%) scale(0.95);
}
.strip-btn:focus-visible {
    outline: 2px solid var(--color-accent-500, #f59e0b);
    outline-offset: 2px;
}

/* Touch screens have no hover: swiping is the control there. */
@media (hover: none) {
    .strip-btn,
    .strip-fade {
        display: none;
    }
}
@media (prefers-reduced-motion: reduce) {
    .strip-btn {
        transition: none;
    }
}
</style>
