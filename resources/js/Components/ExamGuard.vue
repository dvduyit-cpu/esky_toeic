<script setup>
import { computed, nextTick, onMounted, onUnmounted, ref } from 'vue';
import { router } from '@inertiajs/vue3';

const props = defineProps({ submitting: Boolean, submitUrl: String, submitError: String, enterExam:Function, timerStarted:Boolean, mediaReady: {type:Boolean,default:true}, mediaLoading:Boolean, mediaProgress:Object });
const emit = defineEmits(['submit', 'violation', 'retry-media']);
const started = ref(false), covered = ref(true), requesting = ref(false);
const violated = ref(false);
const leavePending = ref(false);
const reason = ref('Click below to enter focused exam mode.');
const fullscreenError = ref('');
const entryEnded = ref(false);
const resumeButton = ref(null);
const fullscreenSupported = computed(() => !!document.fullscreenEnabled && !!document.documentElement.requestFullscreen);
let removeNavigationGuard;

function cover(message, force = false) {
 if (requesting.value && !force) return;
 covered.value = true;
 reason.value = message;
 // Stop listening audio while its question is covered. Recording is left intact.
 document.querySelectorAll('.exam-workspace audio').forEach(audio => audio.pause());
 nextTick(() => resumeButton.value?.focus({ preventScroll: true }));
}
async function resume() {
 if (violated.value || entryEnded.value || !props.mediaReady || requesting.value || props.submitting) return;
 requesting.value = true;
 fullscreenError.value = '';
 try {
  if (fullscreenSupported.value && !document.fullscreenElement) await document.documentElement.requestFullscreen();
  if (document.hidden) return;
  if (!started.value && props.enterExam) {
   try { await props.enterExam(); }
   catch (failure) {
    const status = failure.response?.status;
    entryEnded.value = [401,403,409,419].includes(status);
    fullscreenError.value = status === 409 ? 'This attempt has ended. Reload to see its current status.'
     : status === 403 ? 'Exam access is unavailable or has been revoked. Reload to check your access.'
     : [401,419].includes(status) ? 'Your session has expired. Reload and sign in again.'
     : status === 422 ? 'This exam is outside its scheduled window. Check your exam schedule.'
     : 'Could not enter the exam. Check your connection and try again.';
    return;
   }
  }
  started.value = true;
  if (document.hidden || (fullscreenSupported.value && !document.fullscreenElement)) {
   cover('Click resume to return to the exam.', true);
   return;
  }
  covered.value = false;
  leavePending.value = false;
 } catch {
  fullscreenError.value = 'Please allow fullscreen and try again.';
 } finally { requesting.value = false; }
}
function violation(message) {
 if (!started.value || requesting.value || violated.value || props.submitting) return;
 violated.value = true;
 cover(message + ' Your current answers are being submitted.');
 emit('violation');
}
function requestLeave(message) {
 if (!started.value || requesting.value || violated.value || props.submitting || leavePending.value) return;
 leavePending.value = true;
 cover(message + ' Would you like to submit and finish this attempt?');
}
function confirmLeave() {
 if (!leavePending.value) return;
 leavePending.value = false;
 violation('You confirmed the end of this attempt.');
}
function visibility() { if (document.hidden) requestLeave('You left the exam tab.'); }
function blur() { if (started.value && !leavePending.value && !violated.value) cover('The exam window lost focus. Click resume to continue.'); }
function fullscreen() { if (fullscreenSupported.value && !document.fullscreenElement) requestLeave('You exited fullscreen.'); }
function prevent(event) { event.preventDefault(); }
function keydown(event) {
 const key = event.key.toLowerCase();
 if (event.key === 'PrintScreen' || ((event.metaKey || event.ctrlKey) && event.shiftKey && ['s', '3', '4', '5'].includes(key))) {
  event.preventDefault();
  cover('Exam content is hidden after a screenshot shortcut. Click resume to continue.');
 } else if ((event.ctrlKey || event.metaKey) && ['c', 'x', 'v', 'p', 's', 'a'].includes(key)) {
  event.preventDefault();
 }
}
function beforeUnload(event) { if (entryEnded.value) return; event.preventDefault(); event.returnValue = ''; }
function reloadEntry() { window.location.reload(); }
onMounted(() => {
 document.body.classList.add('exam-session-active');
 window.addEventListener('blur', blur);
 window.addEventListener('beforeunload', beforeUnload);
 document.addEventListener('visibilitychange', visibility);
 document.addEventListener('fullscreenchange', fullscreen);
 document.addEventListener('keydown', keydown, true);
 for (const type of ['copy', 'cut', 'paste', 'contextmenu', 'dragstart']) document.addEventListener(type, prevent, true);
 removeNavigationGuard = router.on('before', event => {
  const visit = event.detail.visit;
  if (props.submitting && visit.method.toLowerCase() === 'post' && visit.url.pathname === props.submitUrl) return;
  requestLeave('You are leaving the exam page.');
  return false;
 });
 nextTick(() => resumeButton.value?.focus());
});
onUnmounted(() => {
 document.body.classList.remove('exam-session-active');
 window.removeEventListener('blur', blur);
 window.removeEventListener('beforeunload', beforeUnload);
 document.removeEventListener('visibilitychange', visibility);
 document.removeEventListener('fullscreenchange', fullscreen);
 document.removeEventListener('keydown', keydown, true);
 for (const type of ['copy', 'cut', 'paste', 'contextmenu', 'dragstart']) document.removeEventListener(type, prevent, true);
 removeNavigationGuard?.();
 if (document.fullscreenElement) document.exitFullscreen().catch(() => {});
});
</script>

<template>
 <div class="exam-guard" :class="{ 'exam-covered': covered }">
  <div class="exam-protected-content" :inert="covered"><slot /></div>
  <div v-if="covered" class="exam-privacy-screen" role="dialog" aria-modal="true" aria-labelledby="exam-privacy-title" aria-describedby="exam-privacy-description">
   <div class="exam-privacy-card">
    <span class="exam-privacy-symbol" aria-hidden="true">▣</span>
    <div class="eyebrow">FOCUSED EXAM MODE</div>
    <h1 id="exam-privacy-title">{{ violated ? 'Finishing exam' : leavePending ? 'Confirm leaving exam' : started ? 'Exam content is hidden' : 'Enter exam' }}</h1>
    <p id="exam-privacy-description">{{ reason }}</p>
    <p v-if="!started" class="exam-privacy-note">{{timerStarted ? 'Your exam timer is already running. Re-entering does not reset it.' : 'The timer starts only after all content is ready and you click Enter exam.'}}</p>
    <div v-if="!mediaReady" class="exam-media-progress" role="status" aria-live="polite">
     <p>{{mediaLoading ? 'Preparing exam images and audio' : 'Some exam media could not be loaded'}}: {{mediaProgress?.completed || 0}} / {{mediaProgress?.total || 0}}</p>
     <progress :value="mediaProgress?.completed || 0" :max="mediaProgress?.total || 1" aria-label="Exam media download"/>
     <p v-if="!mediaLoading">Check your connection and retry before entering the exam.</p>
     <button v-if="!mediaLoading" class="secondary" @click="emit('retry-media')">Retry download</button>
    </div>
    <p class="exam-exit-warning" role="note"><strong>{{ leavePending ? 'OK submits your answers and ends this attempt. Cancel resumes the exam. The timer continues during confirmation.' : 'Leaving the exam requires confirmation. Clicking OK submits and ends the attempt.' }}</strong></p>
    <p class="exam-privacy-note">Copying, pasting and printing are disabled. Switching tabs or leaving fullscreen hides the exam and asks for confirmation.</p>
    <p v-if="!fullscreenSupported" class="exam-privacy-note">Fullscreen is unavailable on this device. Content protection remains active.</p>
    <p v-if="fullscreenError" role="alert" class="error">{{ fullscreenError }}</p>
    <p v-if="violated && submitError" role="alert" class="error">{{ submitError }}</p>
    <template v-if="violated"><p v-if="submitting" role="status">Submitting, please wait…</p><button v-else @click="emit('violation')">Retry submission</button></template>
    <template v-else-if="leavePending"><button ref="resumeButton" class="secondary" :disabled="requesting || submitting || !mediaReady" @click="resume">{{ requesting ? 'Opening…' : 'Cancel, resume exam' }}</button><button :disabled="requesting || submitting" @click="confirmLeave">OK, submit and leave</button></template>
    <template v-else-if="entryEnded"><button @click="reloadEntry">Reload exam status</button></template>
    <template v-else><button ref="resumeButton" :disabled="requesting || submitting || !mediaReady" @click="resume">{{ requesting ? 'Opening…' : started ? 'Resume exam' : 'Enter exam' }}</button>
    <button class="secondary" :disabled="requesting || submitting" @click="emit('submit')">Submit and finish</button></template>
   </div>
  </div>
 </div>
</template>
