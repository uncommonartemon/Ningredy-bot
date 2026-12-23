<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';

// A value that is read in like an instrument's display: its characters run through
// others of the same kind and settle from left to right. The value itself stands in the
// page unseen and holds its own room; the running characters are laid over it, so a line
// around it never wraps or jumps while it settles (letters, unlike tabular digits, differ
// in width). Screen readers get the plain text; a visitor who asked for less motion sees
// it at once.
const props = defineProps({ text: { type: [String, Number], default: '' }, duration: { type: Number, default: 520 }, delay: { type: Number, default: 0 },
    // A value further down the page waits, plain, until its scene comes into view.
    ready: { type: Boolean, default: true } });
const shown = ref(String(props.text ?? ''));
const DIGITS = '0123456789';
const LETTERS = 'ABCDEFGHJKLMNPRSTUVXYZ';
let frame;
let timer;

const scrambled = (char) => {
    if (/\d/.test(char)) return DIGITS[Math.floor(Math.random() * DIGITS.length)];
    if (/\p{L}/u.test(char)) {
        const letter = LETTERS[Math.floor(Math.random() * LETTERS.length)];
        return char === char.toLowerCase() ? letter.toLowerCase() : letter;
    }
    return char;
};

const run = () => {
    cancelAnimationFrame(frame);
    clearTimeout(timer);
    const target = String(props.text ?? '');
    if (typeof window === 'undefined' || window.matchMedia('(prefers-reduced-motion: reduce)').matches || !target || !props.ready) {
        shown.value = target;
        return;
    }
    const chars = [...target];
    shown.value = chars.map(scrambled).join('');
    timer = setTimeout(() => {
        const start = performance.now();
        const tick = (now) => {
            const settled = Math.floor(((now - start) / props.duration) * chars.length);
            shown.value = chars.map((char, index) => (index < settled ? char : scrambled(char))).join('');
            if (settled < chars.length) frame = requestAnimationFrame(tick);
            else shown.value = target;
        };
        frame = requestAnimationFrame(tick);
    }, props.delay);
};

onMounted(run);
watch(() => [props.text, props.ready], run);
onBeforeUnmount(() => { cancelAnimationFrame(frame); clearTimeout(timer); });
</script>

<template>
    <span class="decode-text"><span class="decode-text__value">{{ text }}</span><span class="decode-text__shown" aria-hidden="true">{{ shown }}</span></span>
</template>
