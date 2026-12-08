<script setup>
import { Head, Link, router, usePoll } from '@inertiajs/vue3';
import { computed, ref, watch, onMounted, onUnmounted, nextTick } from 'vue';
import axios from 'axios';
import { useExamContext } from '../../exam-context';
import AppModal from '../../Components/AppModal.vue';
import { scrollToExamQuestion } from '../../exam-paper';
import ExamPaper from '../../Components/ExamPaper.vue';
import CandidateLayout from '../../Layouts/CandidateLayout.vue';
import ExamGuard from '../../Components/ExamGuard.vue';
import ConfirmAction from '../../Components/ConfirmAction.vue';
const props = defineProps({ attempt: Object, exam: Object, questions: Array, server_time: String, retake: Object });
const retakeAction = ref(null);
const receiptRefresh = { only: ['retake'], preserveScroll: true, onBefore: () => !retakeAction.value };
const receiptPoll = usePoll(10000, receiptRefresh, {autoStart: !!props.attempt.submitted_at});
watch(() => props.attempt.submitted_at, submitted => submitted ? receiptPoll.start() : receiptPoll.stop());
function startNextAttempt(){
 if(!props.retake?.can_start)return;
 retakeAction.value={method:'post',url:candidateBase.value+'/accesses/'+props.retake.access_id+'/start',title:'Thi lượt tiếp theo',message:'Bắt đầu bài mới sẽ sử dụng một lượt thi. Bạn đã sẵn sàng?',button:'Bắt đầu thi'};
}
const {context,candidateBase,page}=useExamContext(); const submitOpen=ref(false),recordingBusy=ref({}); const hasPendingRecording=computed(()=>Object.values(recordingBusy.value).some(Boolean));
const examHeader = ref(null);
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
const offset = Date.parse(props.server_time) - Date.now();
const remaining = ref(Math.max(0, Math.ceil((Date.parse(props.attempt.expires_at) - Date.now() - offset) / 1000)));
const sending = ref(false);
const saveStatus = ref('Saved');
const error = ref('');
const count = computed(() => Object.values(answers.value).filter(Boolean).length);
const time = computed(() => `${String(Math.floor(remaining.value / 60)).padStart(2,'0')}:${String(remaining.value % 60).padStart(2,'0')}`);
let timer, debounce, queue = Promise.resolve(), saving = false, pendingSnapshot = null;
let savedAnswers = {...answers.value};
function save() {
 clearTimeout(debounce);
 if (sending.value || props.attempt.submitted_at || remaining.value <= 0) return queue;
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
onMounted(() => { window.addEventListener('beforeunload', warnIfUnsaved); timer = setInterval(() => { remaining.value = Math.max(0, Math.ceil((Date.parse(props.attempt.expires_at) - Date.now() - offset) / 1000)); if (remaining.value === 0 && !props.attempt.submitted_at) submit(false); }, 1000); });
onUnmounted(() => { if (saveStatus.value === 'Pending save…' && !props.attempt.submitted_at) save(); clearInterval(timer); clearTimeout(debounce); window.removeEventListener('beforeunload', warnIfUnsaved); });
</script>
<template><Head :title="exam.title" /><CandidateLayout>
 <template v-if="attempt.submitted_at"><div class="card result-card submission-receipt"><span class="result-icon">✓</span><div class="eyebrow">SUBMITTED SUCCESSFULLY</div><h1>{{ exam.title }}</h1><p class="muted">Attempt {{ attempt.attempt_number }}</p><p>Your answers have been recorded. Your administrator will provide the results.</p><div v-if="retake" class="section-gap"><p>Đã dùng <strong>{{retake.used_attempts}} / {{retake.max_attempts}}</strong> lượt · Còn <strong>{{retake.remaining_attempts}}</strong> lượt thi.</p><div class="actions"><Link v-if="retake.is_available&&retake.active_attempt_id" :href="candidateBase+'/attempts/'+retake.active_attempt_id" class="btn">Tiếp tục bài đang làm</Link><button v-else-if="retake.can_start" type="button" @click="startNextAttempt">Thi lượt tiếp theo</button><button type="button" class="secondary" @click="router.reload(receiptRefresh)">Cập nhật lượt thi</button></div><p v-if="!retake.is_available" class="info-copy">Chưa thể thi trong ngày/ca hiện tại hoặc quyền thi đang tạm ngừng. Vui lòng kiểm tra với quản trị viên.</p><p v-else-if="!retake.remaining_attempts&&!retake.active_attempt_id" class="info-copy">Bạn đã dùng hết lượt. Khi quản trị viên cấp thêm, trang sẽ tự cập nhật.</p></div><Link :href="candidateBase" class="btn">Back to exams</Link></div></template>
 <template v-else><ExamGuard :submit-error="error" @violation="submit(false)" :submitting="sending" :submit-url="candidateBase+'/attempts/'+attempt.id+'/submit'" @submit="submit(true)"><div class="exam-workspace" :style="{'--exam-header-height':headerHeight+'px','--exam-parts-height':partsHeight+'px'}">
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
   <KeepAlive :max="7"><ExamPaper :key="activePart" :section="activeSection" :track="context.slug" v-model="answers" :disabled="sending || remaining === 0" :current-question="currentQuestion" :watermark="page.props.auth.user.name+' - #'+attempt.id" :recording-base="candidateBase+'/attempts/'+attempt.id+'/recordings'" @busy="(id,value)=>recordingBusy[id]=value" @select="currentQuestion=$event"/></KeepAlive>
   <div class="exam-part-navigation"><button class="secondary" :disabled="hasPendingRecording || sections.findIndex(section => section.key === activePart) === 0" @click="activePart = sections[sections.findIndex(section => section.key === activePart) - 1].key">← Previous part</button><span>{{ activeSection?.label }}</span><button class="secondary" :disabled="hasPendingRecording || sections.findIndex(section => section.key === activePart) === sections.length - 1" @click="activePart = sections[sections.findIndex(section => section.key === activePart) + 1].key">Next part →</button></div>
  </div>
  <aside class="exam-navigator" aria-label="Question navigation"><div class="exam-nav-title"><h2>Answer sheet</h2><strong>{{ progress }}%</strong></div><p>Answered <strong>{{ count }}</strong> / {{ questions.length }} questions</p><div class="exam-progress" role="progressbar" :aria-valuenow="count" :aria-valuemax="questions.length" :aria-valuemin="0" aria-label="Answered questions"><span :style="{ width: progress + '%' }"></span></div><div class="exam-nav-legend"><span><i class="done"></i>Answered</span><span><i></i>Unanswered</span></div>
   <div class="exam-nav-parts"><div v-for="section in sections" :key="section.key" class="exam-nav-part"><button class="exam-nav-part-title" :disabled="hasPendingRecording" :aria-pressed="activePart === section.key" @click="activePart = section.key"><strong>{{ section.label }}</strong><span>{{ sectionAnswered(section) }}/{{ section.questions.length }}</span></button><div class="exam-question-grid"><button v-for="question in section.questions" :key="question.id" :class="{ answered: !!answers[question.id], current: currentQuestion === question.id }" :aria-label="'Question ' + question.number + (answers[question.id] ? ', Answered' : ', unanswered')" :aria-current="currentQuestion === question.id ? 'location' : undefined" @click="goToQuestion(section, question)">{{ question.number }}</button></div></div></div>
   <button class="exam-submit" :disabled="sending || hasPendingRecording" @click="submit(true)">{{ sending ? 'Submitting…' : 'Submit exam' }}</button>
  </aside></div>

 </div></ExamGuard></template>
<ConfirmAction :action="retakeAction" @close="retakeAction=null"/><AppModal :open="submitOpen" title="Submit exam" :busy="sending" @close="submitOpen=false"><p>You have answered {{count}} / {{questions.length}} questions. Submitting will finish this attempt.</p><div class="modal-actions"><button class="secondary" @click="submitOpen=false">Continue exam</button><button :disabled="sending||hasPendingRecording" @click="submit(false)">Confirm submission</button></div></AppModal></CandidateLayout></template>
