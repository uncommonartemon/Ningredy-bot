<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { A11y } from 'swiper/modules';
import { Swiper, SwiperSlide } from 'swiper/vue';
import 'swiper/css';
import { shownOnCard } from '../clickedPhoto';
import { useI18n } from '../i18n';
import { shiftIntoSight } from '../keepInSight';

const props = defineProps({ media: { type: Array, default: () => [] }, title: { type: String, default: '' } });
const { locale, t, photoNoticeLines } = useI18n();
const labels = computed(() => ({
    cs: { gallery: 'Fotografie produktu', previous: 'Předchozí fotografie', next: 'Další fotografie', expand: 'Zvětšit fotografii', close: 'Zavřít galerii', photo: 'Fotografie', hint: 'Kliknutím zvětšíte', notice: 'Poznámka k fotografiím' },
    uk: { gallery: 'Фотографії товару', previous: 'Попереднє фото', next: 'Наступне фото', expand: 'Збільшити фото', close: 'Закрити галерею', photo: 'Фото', hint: 'Натисніть, щоб збільшити', notice: 'Примітка до фотографій' },
    en: { gallery: 'Product photos', previous: 'Previous photo', next: 'Next photo', expand: 'Enlarge photo', close: 'Close gallery', photo: 'Photo', hint: 'Click to enlarge', notice: 'Photo details' },
}[locale.value]));
const selected = ref(0);
const swiper = ref(null);
const frame = ref(null);
const thumbnails = ref(null);
const dialog = ref(null);
const closeButton = ref(null);
const isOpen = ref(false);
const failed = ref(new Set());
// A slide asks for its photo when it is the one shown or stands beside it, and keeps it then. A narrow row of slides lies
// within the distance at which a browser loads «lazy» pictures, so left to it a phone loaded every photo at once.
const asked = ref(new Set());
watch([selected, () => props.media], () => {
    asked.value = new Set([...asked.value, ...props.media.slice(Math.max(0, selected.value - 1), selected.value + 2).map((image) => image.id)]);
}, { immediate: true });
// Until a photo is drawn its small copy stands under it: for the first one the very picture the visitor pressed on a card,
// for the others the one of the thumbnail, which is loaded anyway. Not «lazy»: a slide jumped to would stand empty for a
// moment, though its copy is here already.
const arrived = props.media.length ? shownOnCard(props.media[0].url) : null;
const uncovered = ref(new Set());
const underlayOf = (image, index) => (uncovered.value.has(image.id) ? null : (index === 0 && arrived) || image.thumb);
const uncover = (id) => { uncovered.value = new Set([...uncovered.value, id]); };
const photoLoaded = async (event, id) => {
    try { await event.target.decode(); } catch { /* It is drawn as soon as it can be. */ }
    // Decoded is not yet on the screen. The copy lies under the photo and is covered by it, so it may wait for that.
    requestAnimationFrame(() => requestAnimationFrame(() => uncover(id)));
};
const current = computed(() => props.media[selected.value]);
// The notice is said in the visitor's language from the facts the server sends.
const noticeLines = computed(() => photoNoticeLines(current.value?.photo_notice));
let previousOverflow;
let opener;
// The focus goes to the photo shown now. One that did not load has no button; its thumbnail stands for it, below the
// photo, so for the keyboard the page moves to it as well. The photo itself is where the last one was, or slides in there:
// a browser that scrolled to it would push the slider aside.
const focusShown = () => {
    const photo = frame.value.querySelector('.swiper-slide:not([aria-hidden="true"]) .product-gallery__image');
    if (photo) photo.focus({ preventScroll: true });
    else focusThumbnail();
};
const focusThumbnail = () => {
    const thumb = thumbnails.value?.children[selected.value];
    thumb?.focus({ preventScroll: true });
    if (thumb?.matches(':focus-visible')) thumb.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: 'instant' });
};
// A photo that fails under the focus takes its button away, and the keys would be heard no more.
const imageFailed = async (id) => {
    const focused = document.activeElement;
    const within = frame.value?.contains(focused);
    failed.value = new Set([...failed.value, id]);
    await nextTick();
    if (within && !focused.isConnected) focusShown();
};
// A thumbnail is a small copy of the photo. A copy that does not load says nothing of the photo itself, which stays.
const withoutThumb = ref(new Set());
const thumbOf = (image) => (image.thumb && !withoutThumb.value.has(image.id) ? image.thumb : image.url);
const thumbFailed = (image) => {
    if (thumbOf(image) === image.url) imageFailed(image.id);
    else withoutThumb.value = new Set([...withoutThumb.value, image.id]);
};
const rememberSwiper = (value) => { swiper.value = value; };
// The arrows stop at the first and the last photo, as buttons and as keys. A button at its end is only marked so
// (`aria-disabled`): a disabled one drops the focus out of the gallery, and the keys are heard no more.
const select = (index) => {
    selected.value = Math.max(0, Math.min(index, props.media.length - 1));
    swiper.value?.slideTo(selected.value, window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : 320);
};
const onSlide = (value) => { selected.value = value.activeIndex; };
// Whether a key or a button moved the gallery, a photo or a thumbnail that has the focus is carried out of sight,
// so the focus goes along; so it does from a button the photo shown now does not have. The arrows under the photo keep it.
watch(selected, async () => {
    const focused = document.activeElement;
    const onPhoto = focused?.classList.contains('product-gallery__image');
    const within = frame.value?.contains(focused);
    await nextTick();
    const strip = thumbnails.value;
    if (strip?.contains(focused)) focusThumbnail();
    else if (within && (onPhoto || !focused.isConnected)) focusShown();
    const thumb = strip?.children[selected.value];
    if (thumb) strip.scrollTo({ left: thumb.offsetLeft - strip.offsetLeft - (strip.clientWidth - thumb.clientWidth) / 2, behavior: 'instant' });
});
// A browser leaves a control that is partly in sight where it is, and the edge of the strip then cuts its ring. For the
// keyboard only: a strip that moved under a mouse press would lose the click.
const showFocused = ({ target }) => {
    if (!target.matches(':focus-visible')) return;
    const strip = thumbnails.value.getBoundingClientRect();
    const thumb = target.getBoundingClientRect();
    thumbnails.value.scrollLeft -= shiftIntoSight(thumb.left - 6, thumb.right + 6, strip.left, strip.right);
};
const open = (event) => {
    if (!current.value || failed.value.has(current.value.id)) return;
    // The button pressed, not the focus: a press with the mouse on a slide leaves the focus where it was.
    opener = event?.currentTarget ?? document.activeElement;
    previousOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    isOpen.value = true;
    dialog.value.showModal();
    closeButton.value?.focus();
};
const afterClose = () => {
    if (!isOpen.value) return;
    isOpen.value = false;
    document.body.style.overflow = previousOverflow ?? '';
    // Opened from a photo, the focus comes back to the photo shown now: the arrows may have changed it. So it does when
    // the button that opened it is gone, as it is at a photo that did not load. The slider itself never follows the focus
    // (`scrollOnFocus`): the browser gives it back to the photo pressed first, and the slider would go there after it.
    if (opener?.isConnected && !opener.classList.contains('product-gallery__image')) opener.focus({ preventScroll: true });
    else focusShown();
};
const close = () => dialog.value?.close();
const keys = (event) => {
    if (isOpen.value && event.key === 'Tab') {
        const buttons = [...dialog.value.querySelectorAll('button:not([disabled])')];
        const first = buttons[0];
        const last = buttons.at(-1);
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault(); last?.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault(); first?.focus();
        }
    }
    if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
        event.preventDefault();
        select(selected.value + (event.key === 'ArrowLeft' ? -1 : 1));
    }
};
onBeforeUnmount(() => { if (isOpen.value) document.body.style.overflow = previousOverflow ?? ''; });
</script>

<template>
    <section class="product-gallery" :aria-label="labels.gallery" @keydown="keys">
        <!-- The main photo of the first slide is the largest thing on the first screen (decision of 2026-12-24): the head asks for it with the page, and nothing here delays or outruns it. -->
        <div ref="frame" class="product-gallery__frame">
            <Swiper v-if="media.length" :modules="[A11y]" :slides-per-view="1" :space-between="16" :a11y="{ containerMessage: labels.gallery, scrollOnFocus: false }" class="product-gallery__swiper" @swiper="rememberSwiper" @slide-change="onSlide">
                <SwiperSlide v-for="(image, index) in media" :key="image.id" :aria-hidden="selected !== index">
                    <button v-if="!failed.has(image.id)" class="product-gallery__image" type="button" :aria-label="`${labels.expand}: ${image.alt || title}`" :tabindex="selected === index ? 0 : -1" @click="open">
                        <span class="product-gallery__photo">
                            <img v-if="underlayOf(image, index)" class="product-gallery__underlay" fetchpriority="low" decoding="sync" :src="underlayOf(image, index)" alt="" aria-hidden="true" @error="uncover(image.id)" />
                            <img v-if="asked.has(image.id)" class="product-gallery__main" :fetchpriority="index === 0 ? 'high' : 'low'" :loading="index === 0 ? 'eager' : 'lazy'" decoding="async" :src="image.url" :alt="image.alt || title" @load="photoLoaded($event, image.id)" @error="imageFailed(image.id)" />
                        </span>
                    </button>
                    <div v-else class="product-gallery__placeholder"><span aria-hidden="true">◇</span>{{ t('photoUnavailable') }}</div>
                </SwiperSlide>
            </Swiper>
            <div v-else class="product-gallery__placeholder"><svg viewBox="0 0 48 48" aria-hidden="true"><rect x="6" y="9" width="36" height="30" rx="4" /><circle cx="17" cy="19" r="3" /><path d="m7 34 11-10 8 7 7-6 9 9" /></svg>{{ t('photoUnavailable') }}</div>
            <button v-if="current && !failed.has(current.id)" class="product-gallery__expand" type="button" :aria-label="labels.expand" @click="open"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 4H4v5M15 4h5v5M4 15v5h5M20 15v5h-5" /></svg></button>
        </div>
        <div v-if="media.length" class="product-gallery__controls">
            <div class="product-gallery__caption"><span>{{ labels.gallery }}</span><span class="product-gallery__count" role="status" aria-live="polite">{{ String(selected + 1).padStart(2, '0') }} <i>/ {{ String(media.length).padStart(2, '0') }}</i></span></div>
            <div v-if="media.length > 1" class="product-gallery__arrows"><button type="button" :aria-label="labels.previous" :aria-disabled="selected === 0" @click="select(selected - 1)">←</button><button type="button" :aria-label="labels.next" :aria-disabled="selected === media.length - 1" @click="select(selected + 1)">→</button></div>
            <span v-else class="product-gallery__hint">{{ labels.hint }}</span>
        </div>
        <div v-if="media.length > 1" ref="thumbnails" class="product-gallery__thumbs" :aria-label="labels.gallery" @focusin="showFocused">
            <button v-for="(image, index) in media" :key="image.id" type="button" :class="{ active: selected === index }" :aria-label="`${labels.photo} ${index + 1}`" :aria-pressed="selected === index" @click="select(index)"><img v-if="!failed.has(image.id)" fetchpriority="low" loading="lazy" :src="thumbOf(image)" alt="" @error="thumbFailed(image)" /><span v-else>{{ index + 1 }}</span></button>
        </div>
        <aside v-if="current?.photo_notice" class="product-gallery__notice" aria-live="polite">
            <p>{{ labels.notice }}<template v-if="current.photo_notice.source_model">: <strong>{{ current.photo_notice.source_model }}</strong></template>.</p>
            <p v-for="line in noticeLines" :key="line">{{ line }}</p>
        </aside>
        <dialog ref="dialog" class="product-lightbox" :aria-label="`${labels.gallery}: ${title}`" @close="afterClose" @keydown.stop="keys" @click="($event.target === dialog) && close()">
            <div class="product-lightbox__header"><div><span>{{ title }}</span><small>{{ labels.photo }} {{ selected + 1 }} / {{ media.length }}</small></div><button ref="closeButton" type="button" :aria-label="labels.close" @click="close">×</button></div>
            <div class="product-lightbox__image"><img v-if="current && !failed.has(current.id)" :src="current.url" :alt="current.alt || title" @error="imageFailed(current.id)" /><p v-else>{{ t('photoUnavailable') }}</p></div>
            <aside v-if="current?.photo_notice" class="product-gallery__notice" aria-live="polite">
                <p>{{ labels.notice }}<template v-if="current.photo_notice.source_model">: <strong>{{ current.photo_notice.source_model }}</strong></template>.</p>
                <p v-for="line in noticeLines" :key="line">{{ line }}</p>
            </aside>
            <div v-if="media.length > 1" class="product-lightbox__controls"><button type="button" :aria-label="labels.previous" :aria-disabled="selected === 0" @click="select(selected - 1)">← <span>{{ labels.previous }}</span></button><span role="status" aria-live="polite">{{ selected + 1 }} / {{ media.length }}</span><button type="button" :aria-label="labels.next" :aria-disabled="selected === media.length - 1" @click="select(selected + 1)"><span>{{ labels.next }}</span> →</button></div>
        </dialog>
    </section>
</template>
