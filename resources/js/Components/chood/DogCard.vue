<script setup>
import {computed, nextTick, onMounted, onUnmounted, ref, watch} from "vue";
import {getBannerStyle, getFittedFontSize} from "@/utils.js";
import {FontAwesomeIcon} from "@fortawesome/vue-fontawesome";

const props = defineProps({
    dogs: Array,
    maxlength: Number,
    cardHeight: Number,
});
const currentDogIndex = ref(0);
const imageCache = ref(new Set());
const dogBanner = ref(null);
const dogName = ref(null);
const breakMinutesRemaining = ref(null);
const currentDog = computed(() => {
    const index = currentDogIndex.value;
    const dogs = props.dogs;

    return dogs.length ? dogs[index] : null;
});
const iconRefs = ref({});

function setIconRef(index, dir) {
    return (el) => {
        if (el) iconRefs.value[`chood${dir}Icon${index}`] = el;
    };
}

const now = ref(Date.now());
const intervals = [null, null]; // [rotationInterval, clockInterval]

onMounted(() => {
    intervals[1] = setInterval(() => {
        now.value = Date.now();
    }, 60000);
});


const bannerStyle = computed(() =>
    getBannerStyle(currentDog.value, breakTimeLeft.value)
);

function getTimeColor(iconData) {
    const now = new Date();
    if (iconData.completed) return 'text-meadow';
    else if (new Date(iconData.checkout) - now <= 3600000) return 'text-alerted'; // within 1 hour
    else if (new Date(iconData.start) < now) return 'text-sunshine';
    return 'text-white';
}

const maskColor = computed(() => {
    const dog = currentDog.value;
    if (dog?.is_boarding) return 'rgba(135,179,209,0.75)';   // caregiver blue
    if (dog?.is_daycare) return 'rgba(136,201,153,0.75)';   // meadow green
    if (dog?.is_interview) return 'rgba(158,27,50,0.75)';    // crimson red
    return 'rgba(0,0,0,0.75)';                               // black for GRM/TRN
});

const breakTimeLeft = computed(() => {
    const dog = currentDog.value;
    const rb = dog?.active_rest_break;
    if (!rb?.started_at || !rb?.break_type) return null;

    const bt = rb.break_type;
    const start = new Date(rb.started_at);

    switch (bt.behavior) {
        case 'countdown': {
            const duration = rb.rest_minutes ?? bt.duration_minutes;
            const end = new Date(start.getTime() + duration * 60 * 1000);
            const minutesLeft = Math.ceil((end.getTime() - now.value) / (60 * 1000));
            if (minutesLeft > 0) {
                return {
                    minutesLeft,
                    percentElapsed: 1 - minutesLeft / duration,
                    percentRemaining: minutesLeft / duration,
                    expired: false,
                    overrun: false,
                };
            }
            const minutesOver = Math.floor((now.value - end.getTime()) / (60 * 1000));
            return {
                minutesLeft: `+${minutesOver}`,
                percentElapsed: 1,
                percentRemaining: 0,
                expired: true,
                overrun: true,
            };
        }
        case 'lunch': {
            const lunchEnd = rb.lunch_end_at ? new Date(rb.lunch_end_at) : null;
            const onePm = (lunchEnd && !isNaN(lunchEnd.getTime())) ? lunchEnd : (() => { const d = new Date(start); d.setHours(13, 0, 0, 0); return d; })();
            const totalMinutes = Math.max(Math.ceil((onePm.getTime() - start.getTime()) / (60 * 1000)), 1);
            const minutesLeft = Math.ceil((onePm.getTime() - now.value) / (60 * 1000));
            if (minutesLeft > 0) {
                return {
                    minutesLeft,
                    percentElapsed: 1 - minutesLeft / totalMinutes,
                    percentRemaining: minutesLeft / totalMinutes,
                    expired: false,
                    overrun: false,
                };
            }
            const minutesOver = Math.floor((now.value - onePm.getTime()) / (60 * 1000));
            return {
                minutesLeft: `+${minutesOver}`,
                percentElapsed: 1,
                percentRemaining: 0,
                expired: true,
                overrun: true,
            };
        }
        case 'walks_only': {
            const elapsed = Math.floor((now.value - start.getTime()) / (60 * 1000));
            const timeForWalk = elapsed >= bt.duration_minutes;
            return {
                minutesLeft: timeForWalk ? null : (bt.short_label ?? 'EOD'),
                percentElapsed: 0,
                percentRemaining: 1,
                expired: timeForWalk,
                showAlertIcon: timeForWalk,
                expiredLabel: 'Time for a Walk',
            };
        }
        case 'grm_fsg':
            return {minutesLeft: 'FSG', percentElapsed: 0, percentRemaining: 1, expired: false};
        case 'grm_bath': {
            const elapsed = Math.floor((now.value - start.getTime()) / (60 * 1000));
            const checkPhase = elapsed >= bt.duration_minutes;
            return {
                minutesLeft: checkPhase ? null : 'SPA',
                percentElapsed: checkPhase ? 1 : 0,
                percentRemaining: checkPhase ? 0 : 1,
                expired: checkPhase,
                checkPhase,
                showAlertIcon: checkPhase,
                expiredLabel: 'Check Groom Room',
            };
        }
        default: // unlimited
            return {minutesLeft: bt.short_label, percentElapsed: 0, percentRemaining: 1, expired: false};
    }
});

function preloadImage(dog) {
    if (dog.photoUri && !imageCache.value.has(dog.photoUri)) {
        const img = new Image();
        img.onload = () => { imageCache.value = new Set([...imageCache.value, dog.photoUri]); };
        img.onerror = () => console.warn('Failed to load image:', dog.photoUri);
        img.src = dog.photoUri;
    }
}

watch(() => props.dogs, (newDogs, oldDogs) => {
    newDogs.forEach(dog => preloadImage(dog));

    const oldIds = (oldDogs ?? []).map(d => d.id).join(',');
    const newIds = newDogs.map(d => d.id).join(',');
    if (oldIds === newIds) return;

    if (intervals[0]) {
        clearInterval(intervals[0]);
        intervals[0] = null;
    }

    if (newDogs.length > 0) {
        currentDogIndex.value = 0;

        if (newDogs.length > 1) {
            intervals[0] = setInterval(() => {
                currentDogIndex.value = (currentDogIndex.value + 1) % props.dogs.length;
            }, 8000);
        }
    }
}, {immediate: true});

watch([() => props.cardHeight, currentDog], async ([newHeight]) => {
    await nextTick();

    if (dogBanner.value) {
        dogBanner.value.style.fontSize = `${newHeight * 0.07}px`;
        dogBanner.value.style.lineHeight = `${newHeight * 0.09}px`;
        dogBanner.value.style.height = `${newHeight * 0.09}px`;
    }

    if (dogName.value) {
        dogName.value.style.fontSize = `${newHeight * 0.15}px`;
        dogName.value.style.height = `${newHeight * 0.18}px`;

        dogName.value.style.fontSize = getFittedFontSize(dogName.value, dogName.value.offsetWidth);
    }

    if (breakMinutesRemaining.value) {
        breakMinutesRemaining.value.style.fontSize = `${newHeight * .4}px`;
    }

    const size = Math.min(Math.floor(newHeight / 7), 100);
    if (currentDog.value?.left_icons) {
        currentDog.value.left_icons.forEach((icon, index) => {
            const faIcon = iconRefs.value[`choodLIcon${index}`]?.querySelector('.icon-with-outline');
            if (faIcon) {
                faIcon.classList.remove('text-2xl');
                faIcon.style.fontSize = `${size}px`;
            }

            const iconSpan = iconRefs.value[`choodLIcon${index}`]?.querySelector('span');
            if (iconSpan) {
                iconSpan.style.fontSize = `${Math.floor(size * 0.6)}px`;
            }
        });
    }

    if (currentDog.value?.right_icons) {
        currentDog.value.right_icons.forEach((icon, index) => {
            const faIcon = iconRefs.value[`choodRIcon${index}`]?.querySelector('.icon-with-outline');
            if (faIcon) {
                faIcon.classList.remove('text-2xl');
                faIcon.style.fontSize = `${size}px`;
            }

            const iconSpan = iconRefs.value[`choodRIcon${index}`]?.querySelector('span');
            if (iconSpan) {
                iconSpan.style.fontSize = `${Math.floor(size * 0.6)}px`;
            }
        });
    }
}, {immediate: true});

onUnmounted(() => {
    intervals.forEach((i) => i && clearInterval(i));
});
</script>

<template>
    <div v-if="currentDog" :key="currentDog.id" :class="['relative', 'flex', 'flex-col', 'h-full', bannerStyle.class]">

        <div ref="dogBanner" class="text-white text-center z-10">
            {{ bannerStyle.label }}
        </div>


        <div ref="photoContainer" class="relative bg-cover bg-center z-0 overflow-hidden" style="flex: 1 1 auto"
             :style="{ backgroundImage: currentDog.photoUri && imageCache.has(currentDog.photoUri) ? `url('${currentDog.photoUri}')` : 'none' }">

            <svg v-if="breakTimeLeft && !breakTimeLeft.expired" preserveAspectRatio="none"
                 class="absolute top-0 left-0 w-full h-full pointer-events-none z-10" viewBox="0 0 1 1">
                <defs>
                    <mask :id="`revealMask-${currentDog.id}`">
                        <rect x="0" :y="breakTimeLeft.percentElapsed" width="1"
                              :height="1 - breakTimeLeft.percentElapsed" fill="white"/>
                    </mask>
                </defs>

                <rect x="0" y="0" width="1" height="1" :fill="maskColor" :mask="`url(#revealMask-${currentDog.id})`"/>
            </svg>

            <div class="absolute inset-0 flex items-center justify-center z-20 pointer-events-none">
                <FontAwesomeIcon v-if="breakTimeLeft?.showAlertIcon"
                                 :icon="['fas', 'circle-exclamation']"
                                 class="text-alerted drop-shadow-xl"
                                 :style="{ fontSize: cardHeight * 0.4 + 'px' }"/>
                <span v-else ref="breakMinutesRemaining" class="drop-shadow-xl leading-none text-center"
                      :class="breakTimeLeft?.overrun ? 'text-alerted overrun' : 'text-white'">
                    {{ breakTimeLeft?.minutesLeft }}
                </span>
            </div>

            <div v-if="currentDog.left_icons" class="absolute inset-y-0 left-1 flex flex-col py-1">
                <div v-for="(iconData, index) in currentDog.left_icons" :key="index"
                     class="relative flex items-center justify-center mt-2"
                     :style="{ height: props.cardHeight * .12 + 'px' }">
                    <FontAwesomeIcon :icon="['fas', iconData.icon]"
                                     :class="iconData.completed ? 'text-meadow icon-with-outline' : 'text-white icon-with-outline'"
                                     :style="{ fontSize: props.cardHeight * .12 + 'px' }"/>
                    <span v-if="iconData.text"
                          class="absolute inset-0 flex items-center justify-center font-bold pointer-events-none"
                          :style="{fontSize: props.cardHeight * 0.06 + 'px', lineHeight: 1}">
                      {{ iconData.text }}
                    </span>
                </div>
            </div>

            <div v-if="currentDog.right_icons" class="absolute inset-y-0 right-1 flex flex-col py-1">
                <div v-for="(iconData, index) in currentDog.right_icons" :key="index"
                     class="relative flex items-center justify-center mt-2"
                     :style="{ height: props.cardHeight * .12 + 'px' }">
                    <FontAwesomeIcon :icon="['fas', iconData.icon]"
                                     :class="iconData.completed ? 'text-meadow icon-with-outline' : 'text-white icon-with-outline'"
                                     :style="{ fontSize: props.cardHeight * .12 + 'px' }"/>
                    <span v-if="iconData.text"
                          class="absolute inset-0 flex items-center justify-center font-bold pointer-events-none"
                          :style="{fontSize: props.cardHeight * 0.06 + 'px', lineHeight: 1, marginTop: '-1px'}">
                      {{ iconData.text }}
                    </span>
                </div>
            </div>
        </div>

        <div v-if="currentDog.display_name" ref="dogName"
             class="flex items-center justify-center z-20 text-white font-semibold">
            {{ currentDog.display_name.slice(0, props.maxlength) }}
        </div>
    </div>

</template>

<style scoped>
.overrun {
    text-shadow: -2px -2px 0 #000, 2px -2px 0 #000, -2px 2px 0 #000, 2px 2px 0 #000;
}
</style>
