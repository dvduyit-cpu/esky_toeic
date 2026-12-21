<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref, watch, onMounted, onUnmounted, nextTick } from 'vue';
import axios from 'axios';
import { useExamContext } from '../../exam-context';
import AppModal from '../../Components/AppModal.vue';
import { scrollToExamQuestion } from '../../exam-paper';
import ExamPaper from '../../Components/ExamPaper.vue';
import CandidateLayout from '../../Layouts/CandidateLayout.vue';
import ExamGuard from '../../Components/ExamGuard.vue';
import { mediaUrl } from '../../exam-paper';
import { preloadExamMedia, releaseExamMedia } from '../../exam-media-loader';
const props = defineProps({ attempt: Object, exam: Object, questions: Array, server_time: String });
const mediaUrls = [...new Set(props.questions.map(question => mediaUrl(question.display_media_path || question.media_path)).filter(Boolean))];
const mediaProgress = ref({completed:0,total:mediaUrls.length,failed:[]});
const mediaLoading = ref(false), mediaReady = ref(mediaUrls.length === 0);
let mediaController;
async function prepareMedia() {
 if (mediaLoading.value) return;
 mediaLoading.value = true;
 mediaReady.value = false;
 mediaController = new AbortController();
 try {
  const failed = await preloadExamMedia(mediaUrls, {signal:mediaController.signal,onProgress:value=>mediaProgress.value=value});
  mediaReady.value = !mediaController.signal.aborted && failed.length === 0;
 } finally { mediaLoading.value = false; }
}
onMounted(() => { if (!props.attempt.submitted_at) prepareMedia(); });
onUnmounted(() => { mediaController?.abort(); releaseExamMedia(mediaUrls); });
const {context,candidateBase,page}=useExamContext(); const submitOpen=ref(false),recordingBusy=ref({}); const hasPendingRecording=computed(()=>Object.values(recordingBusy.value).some(Boolean));
const examHeader = ref(null);
const examPaper = ref(null);
const headerHeight = ref(100);
const partTabs = ref(null), partsHeight = ref(88);
let headerObserver;
onMounted(() => {
 if (!examHeader.value) return;
 const measure = () => { headerHeight.value = Math.ceil(examHeader.value?.getBoundingClientRect().height || 100); partsHeight.value = Math.ceil(partTabs.value?.getBoundingClientRect().height || 88); };
 measure();
 headerObserver = new ResizeObserver(measure);
 headerObserver.observe(examHeader.value);
 if (partTabs.value) headerObserver.observe(partTabs.value);
});
onUnmounted(() => headerObserver?.disconnect());
const flagStorageKey = 'exam-flags:'+props.attempt.id;
const flags = ref({});
try { const saved=JSON.parse(localStorage.getItem(flagStorageKey)||'{}'); if(saved && typeof saved==='object' && !Array.isArray(saved)) flags.value=saved; } catch {}
watch(flags, value => { try { localStorage.setItem(flagStorageKey,JSON.stringify(value)); } catch {} }, {deep:true});
const answers = ref({ ...(props.attempt.answers || {}) });
const partNames = ['Photographs', 'Question–Response', 'Conversations', 'Short Talks', 'Incomplete Sentences', 'Text Completion', 'Reading Comprehension'];
const numberedQuestions = computed(() => props.questions.map((question, index) => ({ ...question, number: index + 1 })));
const sections = computed(() => context.value.slug === 'toeic'
 ? partNames.map((name, index) => ({ key: String(index + 1), label: `Part ${index + 1}`, name, questions: numberedQuestions.value.filter(question => Number(question.part) === index + 1) }))
 : [...new Set(props.questions.map(question => question.skill || 'general'))].map(skill => ({ key: skill, label: ({ listening: 'Listening', reading: 'Reading', writing: 'Writing', speaking: 'Speaking' })[skill] || 'Exam', name: 'Questions', questions: numberedQuestions.value.filter(question => (question.skill || 'general') === skill) })));
const activePart = ref(sections.value.find(section => section.questions.length)?.key || '1');
const activeSection = computed(() => sections.value.find(section => section.key === activePart.value));
const currentQuestion = ref(activeSection.value?.questions[0]?.id ?? null);
const progress = computed(() => props.questions.length ? Math.round(count.value / props.questions.length * 100) : 0);
const sectionAnswered = section => section.questions.filter(question => answers.value[question.id]).length;
watch(activePart, async () => {
 currentQuestion.value = activeSection.value?.questions[0]?.id ?? null;
 await nextTick();
 document.querySelector('.exam-paper')?.scrollTo({top:0, behavior:'instant'});
}, { flush: 'sync' });
async function goToQuestion(section, question) {
 if (hasPendingRecording.value && section.key !== activePart.value) return;
 activePart.value = section.key;
 currentQuestion.value = question.id;
 await nextTick();
 scrollToExamQuestion(question.id);
}
let offset = Date.parse(props.server_time) - Date.now();
const startedAt = ref(props.attempt.started_at);
const expiresAt = ref(props.attempt.expires_at);
function secondsRemaining() {
 return startedAt.value ? Math.max(0, Math.ceil((Date.parse(expiresAt.value) - Date.now() - offset) / 1000)) : props.exam.duration_minutes * 60;
}
const remaining = ref(secondsRemaining());
async function enterExam() {
 if (!mediaReady.value) throw new Error('Exam media is not ready');
 const {data} = await axios.post(`${candidateBase.value}/attempts/${props.attempt.id}/enter`, {}, {timeout:15000});
 offset = Date.parse(data.server_time) - Date.now();
 startedAt.value = data.started_at;
 expiresAt.value = data.expires_at;
 remaining.value = secondsRemaining();
}
const sending = ref(false);
const saveStatus = ref('Saved');
const error = ref('');
const count = computed(() => Object.values(answers.value).filter(Boolean).length);
const time = computed(() => `${String(Math.floor(remaining.value / 60)).padStart(2,'0')}:${String(remaining.value % 60).padStart(2,'0')}`);
let timer, debounce, queue = Promise.resolve(), saving = false, pendingSnapshot = null;
let savedAnswers = {...answers.value};
function save() {
 clearTimeout(debounce);
 if (!startedAt.value || sending.value || props.attempt.submitted_at || remaining.value <= 0) return queue;
 pendingSnapshot = { ...answers.value };
 saveStatus.value = 'Saving…';
 if (saving) return queue;
 saving = true;
 queue = (async () => {
  try {
   while (pendingSnapshot && !sending.value) {
    const snapshot = pendingSnapshot;
    pendingSnapshot = null;
    const changed=Object.fromEntries([...new Set([...Object.keys(savedAnswers),...Object.keys(snapshot)])].filter(id=>savedAnswers[id]!==snapshot[id]).map(id=>[id,snapshot[id]??null]));
    if(!Object.keys(changed).length){saveStatus.value='Saved';continue;}
    try { await axios.put(`${candidateBase.value}/attempts/${props.attempt.id}/answers`, { answers: changed, partial: true }, { timeout: 10000 }); savedAnswers=snapshot; saveStatus.value = JSON.stringify(snapshot) === JSON.stringify(answers.value) ? 'Saved' : 'Pending save…'; error.value = ''; }
    catch (failure) { pendingSnapshot = null; saveStatus.value = 'Save failed'; error.value = failure.response?.status === 409 ? 'Time is up. Loading your receipt…' : 'Could not save answers. Check your connection and retry.'; }
   }
  } finally { saving = false; }
 })();
 return queue;
}
watch(answers, () => { saveStatus.value = 'Pending save…'; clearTimeout(debounce); debounce = setTimeout(save, 500); }, { deep: true });
async function submit(ask = true) {
 if (sending.value || props.attempt.submitted_at) return;
 if(ask){submitOpen.value=true;return;} submitOpen.value=false;
 sending.value = true;
 clearTimeout(debounce);
 await queue;
 router.post(`${candidateBase.value}/attempts/${props.attempt.id}/submit`, { answers: answers.value }, { onFinish: () => sending.value = false, onError: () => error.value = 'Could not submit. Check your connection and try again.' });
}
function warnIfUnsaved(event) { if (!props.attempt.submitted_at && ['Pending save…','Saving…','Save failed'].includes(saveStatus.value)) { event.preventDefault(); event.returnValue = ''; } }
onMounted(() => { window.addEventListener('beforeunload', warnIfUnsaved); timer = setInterval(() => { remaining.value = secondsRemaining(); if (startedAt.value && remaining.value === 0 && !props.attempt.submitted_at) submit(false); }, 1000); });
onUnmounted(() => { if (saveStatus.value === 'Pending save…' && !props.attempt.submitted_at) save(); clearInterval(timer); clearTimeout(debounce); window.removeEventListener('beforeunload', warnIfUnsaved); });
</script>
<template><Head :title="exam.title" /><CandidateLayout>
 <template v-if="attempt.submitted_at"><div class="card result-card submission-receipt"><span class="result-icon">✓</span><div class="eyebrow">SUBMITTED SUCCESSFULLY</div><h1>{{ exam.title }}</h1><p class="muted">Attempt {{ attempt.attempt_number }}</p><p>Your answers have been recorded. Your administrator will provide the results.</p><Link :href="candidateBase" class="btn">Back to exams</Link></div></template>
 <template v-else><ExamGuard :enter-exam="enterExam" :timer-started="!!startedAt" :media-ready="mediaReady" :media-loading="mediaLoading" :media-progress="mediaProgress" @retry-media="prepareMedia" :submit-error="error" @violation="submit(false)" :submitting="sending" :submit-url="candidateBase+'/attempts/'+attempt.id+'/submit'" @submit="submit(true)"><div class="exam-workspace" :style="{'--exam-header-height':headerHeight+'px','--exam-parts-height':partsHeight+'px'}">
  <header ref="examHeader" class="attempt-toolbar exam-fixed-header" aria-label="Candidate and exam details">
   <div class="exam-candidate-name"><small class="exam-role">Role: {{ ({admin:"Administrator",teacher:"Teacher",student:"Candidate"})[page.props.auth.user.role] || "Candidate" }}</small><span>Full name</span><strong>{{page.props.auth.user.name}}</strong></div>
   <div class="exam-candidate-number"><span>Candidate ID</span><strong>{{page.props.auth.user.email}}</strong></div>
   <div class="exam-header-part"><label for="header-part">Current part</label><select id="header-part" v-model="activePart" :disabled="hasPendingRecording"><option v-for="section in sections" :key="section.key" :value="section.key">{{section.label}}</option></select></div>
   <div class="exam-header-clock"><span>Time remaining</span><strong :class="{'time-warning':remaining<300}" role="timer">{{time}}</strong></div>
   <div class="exam-header-progress"><span>Answered</span><strong>{{count}} / {{questions.length}}</strong></div>
   <div class="exam-header-actions"><span class="save-status" role="status">{{saveStatus}}</span><div class="actions"><button class="secondary" :disabled="sending||remaining===0" @click="save">Retry save</button><button :disabled="sending||hasPendingRecording" @click="submit(true)">{{sending?'Submitting…':'Submit'}}</button></div></div>
  </header>


  <div v-if="error" class="notice error-notice" role="alert">{{ error }}</div>
  <nav ref="partTabs" class="exam-part-tabs" :style="{'--exam-part-count':sections.length}" aria-label="Exam parts"><button v-for="section in sections" :key="section.key" type="button" :disabled="hasPendingRecording" :class="{ active: activePart === section.key }" :aria-pressed="activePart === section.key" @click="activePart = section.key"><strong>{{ section.label }}</strong><span v-if="context.slug!=='toeic'">{{ section.name }}</span><small>{{ section.questions.length }} questions</small></button></nav>
  <div class="exam-columns"><div class="exam-paper">
   <KeepAlive :max="7"><ExamPaper ref="examPaper" :key="activePart" :section="activeSection" :track="context.slug" v-model="answers" v-model:flags="flags" :disabled="sending || remaining === 0" :current-question="currentQuestion" :watermark="page.props.auth.user.name+' - #'+attempt.id" :recording-base="candidateBase+'/attempts/'+attempt.id+'/recordings'" @busy="(id,value)=>recordingBusy[id]=value" @select="currentQuestion=$event"/></KeepAlive>
   <div class="exam-part-navigation"><button class="secondary" :disabled="hasPendingRecording || sections.findIndex(section => section.key === activePart) === 0" @click="activePart = sections[sections.findIndex(section => section.key === activePart) - 1].key">← Previous part</button><button v-if="examPaper?.passageNavigation.visible" type="button" class="secondary" :disabled="examPaper.passageNavigation.index===0" @click="examPaper.moveGroup(-1)">&larr; Previous passage</button><span>{{ activeSection?.label }}<template v-if="examPaper?.passageNavigation.visible"> &middot; Passage {{examPaper.passageNavigation.index+1}} / {{examPaper.passageNavigation.total}}</template></span><button v-if="examPaper?.passageNavigation.visible" type="button" class="secondary" :disabled="examPaper.passageNavigation.index>=examPaper.passageNavigation.total-1" @click="examPaper.moveGroup(1)">Next passage &rarr;</button><button class="secondary" :disabled="hasPendingRecording || sections.findIndex(section => section.key === activePart) === sections.length - 1" @click="activePart = sections[sections.findIndex(section => section.key === activePart) + 1].key">Next part →</button></div>
  </div>
  <aside class="exam-navigator" aria-label="Question navigation"><div class="exam-nav-title"><h2>Answer sheet</h2><strong>{{ progress }}%</strong></div><p>Answered <strong>{{ count }}</strong> / {{ questions.length }} questions</p><div class="exam-progress" role="progressbar" :aria-valuenow="count" :aria-valuemax="questions.length" :aria-valuemin="0" aria-label="Answered questions"><span :style="{ width: progress + '%' }"></span></div><div class="exam-nav-legend"><span><i class="done"></i>Answered</span><span><i></i>Unanswered</span><span><i class="flagged"></i>Flagged</span></div>
   <div class="exam-nav-parts"><div v-for="section in sections" :key="section.key" class="exam-nav-part"><button class="exam-nav-part-title" :disabled="hasPendingRecording" :aria-pressed="activePart === section.key" @click="activePart = section.key"><strong>{{ section.label }}</strong><span>{{ sectionAnswered(section) }}/{{ section.questions.length }}</span></button><div class="exam-question-grid"><button v-for="question in section.questions" :key="question.id" :class="{ answered: !!answers[question.id], current: currentQuestion === question.id, flagged: !!flags[question.id] }" :aria-label="'Question ' + question.number + (answers[question.id] ? ', Answered' : ', unanswered') + (flags[question.id] ? ', Flagged' : '')" :aria-current="currentQuestion === question.id ? 'location' : undefined" @click="goToQuestion(section, question)">{{ question.number }}</button></div></div></div>
   <button class="exam-submit" :disabled="sending || hasPendingRecording" @click="submit(true)">{{ sending ? 'Submitting…' : 'Submit exam' }}</button>
  </aside></div>

 </div></ExamGuard></template>
<AppModal :open="submitOpen" title="Submit exam" :busy="sending" @close="submitOpen=false"><p>You have answered {{count}} / {{questions.length}} questions. Submitting will finish this attempt.</p><div class="modal-actions"><button class="secondary" @click="submitOpen=false">Continue exam</button><button :disabled="sending||hasPendingRecording" @click="submit(false)">Confirm submission</button></div></AppModal></CandidateLayout></template>
