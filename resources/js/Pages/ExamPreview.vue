<script setup>
import { computed, ref, shallowRef, watch, nextTick, onMounted, onUnmounted } from 'vue';
import axios from 'axios';
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import AppLayout from '../Layouts/AppLayout.vue';
import AppModal from '../Components/AppModal.vue';
import FormErrors from '../Components/FormErrors.vue';
import QuestionImage from '../Components/QuestionImage.vue';
import RichTextEditor from '../Components/RichTextEditor.vue';
import ExamPaper from '../Components/ExamPaper.vue';
import { examSections, scrollToExamQuestion, mediaUrl, groupQuestions } from '../exam-paper';
import { resolveBlankReferences } from '../blank-references';
import { useExamContext } from '../exam-context';
const props = defineProps({exam:Object,questions:Array,question_index:Array,active_part:String});
const {base,context} = useExamContext();
const sections = computed(() => examSections(props.question_index,context.value.slug));
const activePart = ref(String(props.active_part));
const cache = shallowRef({[props.active_part]:props.questions});
const loading = ref(false),loadError = ref('');
let pending = null, preloadController = null, preloadPromise = null, preloadTimer;
function preloadParts(){
 if(preloadPromise)return preloadPromise;
 const controller=new AbortController();preloadController=controller;
 preloadPromise=axios.get(`${base.value}/exams/${props.exam.id}/preview/preload`,{signal:controller.signal,timeout:20000})
  .then(({data})=>{
   if(controller.signal.aborted)return;
   const loaded={};
   for(const question of data.questions){
    const key=String(context.value.slug==='toeic'?question.part:(question.skill||'general'));
    (loaded[key] ||= []).push(question);
   }
   for(const part of sections.value)loaded[part.key] ||= [];
   cache.value={...loaded,...cache.value};
  }).catch(()=>{if(preloadController===controller)preloadPromise=null;});
 return preloadPromise;
}
function resetPreload(){clearTimeout(preloadTimer);preloadController?.abort();preloadPromise=null;preloadTimer=setTimeout(preloadParts,150);}
onMounted(resetPreload);
const section = computed(() => {
 const metadata=sections.value.find(section => section.key===activePart.value);
 if(!metadata)return null;
 const numbers=new Map(metadata.questions.map(question=>[question.id,question.number]));
 return {...metadata,questions:(cache.value[activePart.value] || []).map(question=>({...question,number:numbers.get(question.id)}))};
});
async function loadPart(key) {
 if(!cache.value[key] && preloadPromise){
  loading.value=true;
  await preloadPromise;
  if(activePart.value!==key)return;
 }
 if(pending?.key===key)return pending.promise;
 pending?.controller.abort();
 if(cache.value[key]){loading.value=false;loadError.value='';return;}
 const controller=new AbortController();
 loading.value=true;loadError.value='';
 const promise=axios.get(`${base.value}/exams/${props.exam.id}/preview/part/${key}`,{signal:controller.signal,timeout:15000})
  .then(({data})=>{cache.value={...cache.value,[key]:data.questions};})
  .catch(error=>{if(!axios.isCancel(error))loadError.value='Could not load this part. Please retry.';})
  .finally(()=>{if(pending?.controller===controller){loading.value=false;pending=null;}});
 pending={key,controller,promise};
 return promise;
}
watch(()=>props.questions,()=>{
 pending?.controller.abort();pending=null;loading.value=false;
 cache.value={[props.active_part]:props.questions};resetPreload();activePart.value=String(props.active_part);
});
const blankCheck = ref(null), checkingBlanks = ref(false);
async function checkBlanks() {
 checkingBlanks.value=true;blankCheck.value=null;
 try {
  const {data}=await axios.get(`${base.value}/exams/${props.exam.id}/preview/part/6`,{timeout:15000});
  const numbers=new Map(sections.value.find(part=>part.key==='6')?.questions.map(question=>[question.id,question.number]) || []);
  const groups=groupQuestions(data.questions.map(question=>({...question,number:numbers.get(question.id)})),'toeic');
  blankCheck.value={groups:groups.map(group=>({first:group.questions[0].number,...resolveBlankReferences(group)}))};
 } catch {blankCheck.value={error:'Không tải được Part 6. Vui lòng bấm Check để thử lại.'};}
 finally {checkingBlanks.value=false;}
}
watch(()=>props.questions,()=>{blankCheck.value=null;});
const flags = ref({});
const paper = ref(null),answers = ref({}),editing = ref(null),currentQuestion = ref(null);
const form = useForm({content:'',options:{A:'',B:'',C:'',D:''},correct_option:'A',explanation:'',passage:'',media_path:'',media_file:null});
watch(activePart, key => {currentQuestion.value=null;paper.value?.scrollTo({top:0});loadPart(key);}, {flush:'sync'});
async function goToQuestion(part,question) {
 activePart.value = part.key;
 currentQuestion.value = question.id;
 await loadPart(part.key);
 await nextTick();
 scrollToExamQuestion(question.id);
}
function edit(question) {
 editing.value = question;
 form.clearErrors();
 Object.assign(form,{content:question.content,options:{A:'',B:'',C:'',D:'',...question.options},correct_option:question.correct_option || 'A',explanation:question.explanation || '',passage:question.passage || '',media_path:question.media_path || '',media_file:null});
}
function save() {
 form.transform(data=>({...data,_method:'put'})).post(`${base.value}/exams/${props.exam.id}/questions/${editing.value.id}`,{preserveScroll:true,forceFormData:true,onSuccess:()=>{editing.value=null;answers.value={};}});
}
const uploadPreview=ref(''),imageExpanded=ref(false);
const imagePreview=computed(()=>uploadPreview.value || (/\.(png|jpe?g|webp)$/i.test(form.media_path) ? mediaUrl(form.media_path) : null));
watch(()=>form.media_file,file=>{
 if(uploadPreview.value)URL.revokeObjectURL(uploadPreview.value);
 uploadPreview.value=file ? URL.createObjectURL(file) : '';
 imageExpanded.value=false;
});
function chooseImage(event){
 const file=event.target.files?.[0];
 form.clearErrors('media_file');
 if(file && file.size>8*1024*1024){form.setError('media_file','Ảnh tối đa 8 MB.');form.media_file=null;event.target.value='';return;}
 form.media_file=file || null;
}
watch(editing,value=>{if(!value){form.media_file=null;imageExpanded.value=false;}});
onUnmounted(()=>{clearTimeout(preloadTimer);preloadController?.abort();pending?.controller.abort();if(uploadPreview.value)URL.revokeObjectURL(uploadPreview.value);});
function closeExam() {
 router.put(`${base.value}/exams/${props.exam.id}/status`,{status:'draft'},{preserveScroll:true});
}
</script>
<template><Head :title="'Xem đề · '+exam.title"/><AppLayout><div class="exam-workspace admin-exam-preview">
 <header class="preview-toolbar"><div><span class="eyebrow">ADMIN · EXAM PREVIEW</span><h1>{{exam.title}}</h1><small>{{question_index.length}} questions · {{exam.duration_minutes}} minutes · {{exam.status==='draft'?'Bản nháp':'Đang mở thi'}}</small></div><div class="actions"><button v-if="exam.status==='published'" class="secondary" @click="closeExam">Đóng đề để chỉnh sửa</button><Link :href="base+'/exams'" class="btn secondary">Quay lại danh sách</Link></div></header>
 <section v-if="context.slug==='toeic'" class="card" aria-label="Xử lý chỗ trống Part 6">
  <strong>Hai hướng xử lý chỗ trống Part 6</strong>
  <p><b>1. Sửa khi hiển thị:</b> Giữ nhãn cũ như [143] trong dữ liệu. Màn hình tự đổi nhãn trong bài đọc và lời hỏi theo số câu của đề khi liên kết hợp lệ.</p>
  <p><b>2. Dùng mã cố định:</b> Trong “Sửa tư liệu” và “Edit question”, dùng cùng mã <code v-pre>{{blank_1}}</code>, <code v-pre>{{blank_2}}</code>… cho từng chỗ trống và lời hỏi tương ứng. Màn hình tự hiển thị số câu. Chỉ lưu sau khi đã kiểm tra nội dung.</p>
  <button type="button" class="secondary" :disabled="checkingBlanks" @click="checkBlanks">{{checkingBlanks?'Đang kiểm tra…':'Check chỗ trống'}}</button>
  <div v-if="blankCheck" role="status" aria-live="polite">
   <p v-if="blankCheck.error">{{blankCheck.error}}</p>
   <template v-else>
    <p v-if="!blankCheck.groups.length">Đề chưa có câu Part 6.</p>
    <div v-for="result in blankCheck.groups" :key="result.first">
     <p><b>Cụm từ câu {{result.first}}:</b> {{result.issues.length?'Cần kiểm tra — giữ nguyên nội dung hiển thị.':'Khớp chỗ trống với câu hỏi.'}}</p>
     <ul v-if="result.issues.length"><li v-for="issue in result.issues" :key="issue">{{issue}}</li></ul>
     <p v-else>{{result.mappings.map(item=>`${item.source} → [${item.number}]`).join(' · ')}}</p>
    </div>
   </template>
  </div>
 </section>
 <nav class="exam-part-tabs" :style="{'--exam-part-count':sections.length}" aria-label="Exam parts"><button v-for="part in sections" :key="part.key" :class="{active:activePart===part.key}" :aria-pressed="activePart===part.key" @pointerenter="preloadParts" @focus="preloadParts" @click="activePart=part.key"><strong>{{part.label}}</strong><small>{{part.questions.length}} questions</small></button></nav>
 <div class="exam-columns"><main ref="paper" class="exam-paper"><div v-if="loading" class="preview-loading" role="status">Loading part...</div><div v-else-if="loadError" class="preview-loading" role="alert">{{loadError}} <button class="secondary" @click="loadPart(activePart)">Retry</button></div><KeepAlive :max="7"><ExamPaper v-if="!loading && !loadError" :key="activePart" :section="section" :track="context.slug" v-model="answers" v-model:flags="flags" :current-question="currentQuestion" :editable="exam.status==='draft'" @edit="edit" @edit-material="edit" @select="currentQuestion=$event"/></KeepAlive></main>
 <aside class="exam-navigator"><div class="exam-nav-title"><h2>Answer sheet</h2></div><p>Chọn số câu để xem. Nhấn Edit question để sửa nội dung và đáp án.</p><div class="exam-nav-parts"><div v-for="part in sections" :key="part.key" class="exam-nav-part"><button class="exam-nav-part-title" @pointerenter="preloadParts" @focus="preloadParts" @click="activePart=part.key"><strong>{{part.label}}</strong><span>{{part.questions.length}}</span></button><div class="exam-question-grid"><button v-for="question in part.questions" :key="question.id" :class="{current:currentQuestion===question.id,answered:!!answers[question.id],flagged:!!flags[question.id]}" :aria-label="'Question '+question.number+(flags[question.id] ? ', Flagged' : '')" @click="goToQuestion(part,question)">{{question.number}}</button></div></div></div></aside></div>
 </div>
 <AppModal :open="!!editing" title="Chỉnh sửa câu hỏi trong đề" wide :busy="form.processing" @close="editing=null"><form v-if="editing" @submit.prevent="save"><FormErrors :errors="form.errors"/><p class="notice">Thay đổi áp dụng cho đề này. Bài làm đã bắt đầu và các đề khác giữ nguyên nội dung.</p><div class="field"><label for="preview-content">Nội dung câu hỏi</label><RichTextEditor id="preview-content" v-model="form.content" :maxlength="10000"/></div><template v-if="editing.kind==='mcq'"><div class="formgrid"><div v-for="key in ['A','B','C','D']" :key="key" class="field"><label :for="'preview-option-'+key">Phương án {{key}}</label><RichTextEditor :id="'preview-option-'+key" v-model="form.options[key]" :maxlength="10000"/></div></div><div class="field"><label for="preview-correct">Đáp án đúng</label><select id="preview-correct" v-model="form.correct_option"><option v-for="key in ['A','B','C','D']" :key="key" :value="key">{{key}}</option></select></div></template><template v-if="editing.question_group_id"><div class="field"><label for="preview-passage">Tư liệu chung của nhóm câu hỏi</label><RichTextEditor id="preview-passage" v-model="form.passage"/></div></template><div class="field"><label for="preview-media">Media path</label><input id="preview-media" v-model="form.media_path" maxlength="500"/><button v-if="imagePreview" type="button" class="editor-media-button" @click="imageExpanded=!imageExpanded" :aria-expanded="imageExpanded"><QuestionImage :src="imagePreview" alt="Question image preview" class="editor-media-preview" :max-height="imageExpanded ? '65dvh' : '260px'"/><span>{{imageExpanded?'Collapse image':'Click to enlarge image'}}</span></button><audio v-else-if="mediaUrl(form.media_path)" :src="mediaUrl(form.media_path)" controls preload="none"/><label for="preview-image-file">Choose image from your computer</label><input id="preview-image-file" :key="editing.id" type="file" accept="image/jpeg,image/png,image/webp" :disabled="form.processing" @change="chooseImage"/><small>JPG, PNG, WebP - Max 8 MB. Saved when you confirm your changes.</small><p v-if="form.errors.media_file" class="error">{{form.errors.media_file}}</p><span v-if="form.progress" role="status">Uploading {{form.progress.percentage}}%</span></div><div class="field"><label for="preview-explanation">Giải thích / hướng dẫn chấm</label><RichTextEditor id="preview-explanation" v-model="form.explanation" :maxlength="20000"/></div><div class="modal-actions"><button type="button" class="secondary" :disabled="form.processing" @click="editing=null">Hủy</button><button :disabled="form.processing">Lưu và xem lại</button></div></form></AppModal>
</AppLayout></template>
