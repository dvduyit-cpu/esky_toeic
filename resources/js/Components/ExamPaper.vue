<script setup>
import { computed, ref, watch, onDeactivated } from 'vue';
import QuestionImage from './QuestionImage.vue';
import RichContent from './RichContent.vue';
import RecordingAnswer from './RecordingAnswer.vue';
import { usePage } from '@inertiajs/vue3';
import { groupQuestions, mediaUrl } from '../exam-paper';
const props = defineProps({ section:Object, track:String, disabled:Boolean, currentQuestion:Number, watermark:String, recordingBase:String, editable:Boolean });
const answers = defineModel({type:Object,default:()=>({})});
const emit = defineEmits(['busy','edit','edit-material','select']);
const paperRoot = ref(null);
const page = usePage();
const brand = computed(() => page.props?.branding?.software_name || 'E-SKY EXAM');
onDeactivated(() => paperRoot.value?.querySelectorAll('audio').forEach(audio => audio.pause()));
const groups = computed(() => props.section ? groupQuestions(props.section.questions, props.track) : []);
const groupIndex = ref(0);
const pagedReading = computed(() => props.track === 'toeic' && [6,7].includes(Number(props.section?.key)) && groups.value.length > 1);
const visibleGroups = computed(() => pagedReading.value ? groups.value.slice(groupIndex.value,groupIndex.value+1) : groups.value);
watch(() => [props.section?.key,props.currentQuestion,groups.value], () => {
 const index=groups.value.findIndex(group=>group.questions.some(question=>question.id===props.currentQuestion));
 groupIndex.value=index>=0?index:Math.min(groupIndex.value,Math.max(0,groups.value.length-1));
}, {immediate:true,flush:'sync'});
function moveGroup(step){groupIndex.value+=step;emit('select',visibleGroups.value[0]?.questions[0].id);paperRoot.value?.closest('.exam-paper')?.scrollTo({top:0,behavior:'instant'});}
const isListening = computed(() => props.track === 'toeic' && Number(props.section?.key) <= 4);
const answeredCount = computed(() => props.section?.questions.filter(question => answers.value[question.id]).length || 0);
</script>
<template>
   <section v-if="section" ref="paperRoot" :key="section.key" :aria-label="section.label">
    <header class="exam-section-heading"><div><span class="eyebrow">{{ track === 'toeic' ? (Number(section.key) <= 4 ? 'LISTENING' : 'READING') : 'EXAM CONTENT' }}</span><h2>{{ section.label }}<template v-if="track!=='toeic'"> · {{ section.name }}</template></h2></div><span>{{ answeredCount }} / {{ section.questions.length }} Answered</span></header>
    <div v-if="!section.questions.length" class="exam-empty">This part has no questions.</div>
    <nav v-if="pagedReading" class="reading-group-navigation" aria-label="Reading passages"><button class="secondary" :disabled="groupIndex===0" @click="moveGroup(-1)">← Previous passage</button><span>Passage {{groupIndex+1}} / {{groups.length}} · Questions {{visibleGroups[0]?.questions[0].number}}–{{visibleGroups[0]?.questions.at(-1).number}}</span><button class="secondary" :disabled="groupIndex===groups.length-1" @click="moveGroup(1)">Next passage →</button></nav>
    <div v-for="group in visibleGroups" :key="group.questions[0].id" class="exam-question-group" :class="{ 'reading-split': group.split, 'listening-row': isListening }">
     <aside v-if="group.split" class="reading-passage-panel" :aria-label="'Material for questions '+group.questions[0].number+' to '+group.questions[group.questions.length-1].number">
      <header class="reading-passage-heading"><strong>Source material</strong><button v-if="editable" type="button" class="secondary" @click="emit('edit-material',group.questions[0])">Sửa tư liệu</button><span>Question {{group.questions[0].number}}–{{group.questions[group.questions.length-1].number}}</span></header>
      <div class="reading-passage-body"><div v-if="watermark" class="exam-watermark" aria-hidden="true"><span class="brand-copy"><strong>{{brand}}</strong><small>{{watermark}}</small></span></div><RichContent v-if="group.passage" class="passage" :value="group.passage"/><template v-if="mediaUrl(group.media_path)"><audio v-if="/\.(mp3|wav|ogg)$/i.test(group.media_path)" :src="mediaUrl(group.media_path)" controls preload="none"/><QuestionImage v-else :max-height="isListening ? '220px' : undefined" :src="mediaUrl(group.display_media_path || group.media_path)" alt="Source material" class="question-image"/></template></div>
     </aside>
     <div class="reading-answer-panel">
  <fieldset v-for="question in group.questions"  :key="question.id"  :id="`exam-question-${question.id}`" tabindex="-1" @click="emit('select',question.id)" @focusin="emit('select',question.id)" class="card question-card" :class="{ 'question-current': currentQuestion === question.id }" :disabled="disabled && !editable"><legend>Question {{ question.number }} · {{track==='toeic'?'Part '+question.part:({listening:'Listening',reading:'Reading',writing:'Writing',speaking:'Speaking'})[question.skill]||'Course exam'}}</legend><div v-if="watermark" class="exam-watermark" aria-hidden="true"><span class="brand-copy"><strong>{{brand}}</strong><small>{{watermark}}</small></span></div><RichContent v-if="!group.split && question.passage" class="passage" :value="question.passage"/><template v-if="!group.split && mediaUrl(question.media_path)"><audio v-if="/\.(mp3|wav|ogg)$/i.test(question.media_path)" :src="mediaUrl(question.media_path)" controls preload="none" /><QuestionImage v-else :max-height="isListening ? '220px' : undefined" :src="mediaUrl(question.display_media_path || question.media_path)" alt="Question material" class="question-image" /></template><button v-if="editable" type="button" class="secondary question-edit-button" @click="emit('edit',question)">Edit question</button><RichContent class="question-content" :value="question.content"/><textarea :disabled="disabled" v-if="question.kind==='essay'" v-model="answers[question.id]" class="question-response" rows="8" maxlength="20000" :aria-label="'Answer for question '+question.number" placeholder="Enter your answer…"/><RecordingAnswer v-else-if="question.kind==='speaking' && recordingBase" :url="recordingBase+'/'+question.id" :saved="answers[question.id]==='recorded'" :disabled="disabled && !editable" @saved="answers[question.id]='recorded'" @busy="value=>emit('busy', question.id, value)"/><template v-else v-for="(option, key) in question.options" :key="key"><label v-if="option" class="answer-option" :class="{ selected: answers[question.id] === key }"><input v-model="answers[question.id]" type="radio" :disabled="disabled" :name="`question-${question.id}`" :value="key" /><strong>{{ key }}.</strong><RichContent :value="option"/></label></template></fieldset></div></div>
   </section>
</template>
