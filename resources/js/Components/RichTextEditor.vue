<script setup>
import { ref, watch, onMounted } from 'vue';
import { safeRichText } from '../rich-text';
const props = defineProps({ modelValue: String, id: String, maxlength: {type: Number, default: 60000} });
const emit = defineEmits(['update:modelValue']);
const editor = ref(null);
const commands = [['bold','B'],['italic','I'],['underline','U'],['strikeThrough','Gạch ngang'],['subscript','X₂'],['superscript','X²'],['justifyLeft','Căn trái'],['justifyCenter','Căn giữa'],['justifyRight','Căn phải'],['justifyFull','Căn đều'],['outdent','Giảm thụt lề'],['indent','Thụt lề'],['removeFormat','X₂a ??nh d?ng'],['insertUnorderedList','• List'],['insertOrderedList','1. List'],['undo','Undo'],['redo','Redo']];
function sync() { if (editor.value && editor.value.innerHTML !== props.modelValue) editor.value.innerHTML = safeRichText(props.modelValue); }
onMounted(sync);
watch(() => props.modelValue, () => { if (document.activeElement !== editor.value) sync(); });
function update() { emit('update:modelValue', safeRichText(editor.value.innerHTML)); }
function command(name, value = null) { editor.value.focus(); document.execCommand(name, false, value); update(); }
function paste(event) {
 event.preventDefault();
 const html = event.clipboardData.getData('text/html');
 document.execCommand(html ? 'insertHTML' : 'insertText', false, html ? safeRichText(html) : event.clipboardData.getData('text/plain'));
 update();
}
</script>
<template><div class="rich-editor"><div class="rich-toolbar" role="toolbar" aria-label="Text formatting"><select aria-label="Kiểu đoạn văn" @change="command('formatBlock',$event.target.value);$event.target.value=''"><option value="" disabled selected>Kiểu đoạn văn</option><option value="p">Văn bản thường</option><option value="h2">Tiêu đề lớn</option><option value="h3">Tiêu đề nhỏ</option><option value="blockquote">Trích dẫn</option></select><button v-for="[name,label] in commands" :key="name" type="button" class="secondary" :aria-label="name" @mousedown.prevent @click="command(name)">{{label}}</button></div><div ref="editor" :id="id" class="rich-editor-body" contenteditable="true" role="textbox" aria-label="Nội dung văn bản" aria-multiline="true" spellcheck="true" @input="update" @paste="paste"/><small>{{(modelValue || '').length}} / {{maxlength}}</small></div></template>
