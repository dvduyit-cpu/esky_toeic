<script setup>
import {computed,onMounted,onUnmounted,ref,useId} from 'vue';
const props=defineProps({modelValue:{type:Array,default:()=>[]},options:{type:Array,default:()=>[]},placeholder:{type:String,default:'Tất cả'},label:{type:String,default:'Chọn bộ lọc'}});
const emit=defineEmits(['update:modelValue']);
const root=ref(null),trigger=ref(null),opened=ref(false),search=ref(''),panelId=useId();
const visible=computed(()=>props.options.filter(option=>option.name.toLocaleLowerCase('vi').includes(search.value.toLocaleLowerCase('vi'))));
const caption=computed(()=>props.modelValue.length===0?props.placeholder:props.modelValue.length===1?(props.options.find(option=>Number(option.id)===Number(props.modelValue[0]))?.name||'Đã chọn 1 khóa'):'Đã chọn '+props.modelValue.length+' khóa thi');
function selected(id){return props.modelValue.some(value=>Number(value)===Number(id));}
function toggle(id,checked){emit('update:modelValue',checked?[...props.modelValue,Number(id)]:props.modelValue.filter(value=>Number(value)!==Number(id)));}
function outside(event){if(root.value&&!root.value.contains(event.target))opened.value=false;}
function close(){opened.value=false;trigger.value?.focus();}
onMounted(()=>document.addEventListener('pointerdown',outside));
onUnmounted(()=>document.removeEventListener('pointerdown',outside));
</script>
<template>
<div ref="root" class="checkbox-select" @keydown.esc.prevent.stop="close">
  <button ref="trigger" type="button" class="secondary checkbox-select-trigger" :aria-label="label+': '+caption" :aria-expanded="opened" :aria-controls="panelId" @click="opened=!opened"><span>{{caption}}</span><span aria-hidden="true">▾</span></button>
  <div v-if="opened" :id="panelId" class="checkbox-select-panel" role="group" :aria-label="label">
    <input v-model="search" type="search" placeholder="Tìm khóa thi…" aria-label="Tìm trong danh sách khóa thi" @keydown.enter.prevent/>
    <div class="checkbox-select-tools"><button type="button" class="secondary" :disabled="!options.length" @click="emit('update:modelValue',options.map(option=>Number(option.id)))">Chọn tất cả</button><button type="button" class="secondary" :disabled="!modelValue.length" @click="emit('update:modelValue',[])">Bỏ chọn</button></div>
    <div class="checkbox-select-options"><label v-for="option in visible" :key="option.id"><input type="checkbox" :checked="selected(option.id)" @change="toggle(option.id,$event.target.checked)"/><span>{{option.name}}</span></label><p v-if="!visible.length">Không có khóa thi phù hợp.</p></div>
    <div class="checkbox-select-footer"><span>{{modelValue.length?modelValue.length+' khóa đã chọn':placeholder}}</span><button type="button" class="secondary" @click="close">Xong</button></div>
  </div>
</div>
</template>
<style scoped>
.checkbox-select{position:relative;min-width:0;width:100%}
.checkbox-select-trigger{display:flex;align-items:center;justify-content:space-between;gap:12px;width:100%;min-height:42px;margin:0;text-align:left;font-weight:400;color:var(--text,#172b43);background:var(--surface,#fff);border:1px solid var(--line,#d7e2f1)}
.checkbox-select-trigger>span:first-child{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.checkbox-select-panel{position:absolute;top:calc(100% + 6px);left:0;z-index:40;width:100%;min-width:260px;box-sizing:border-box;padding:12px;border:1px solid var(--line,#d7e2f1);border-radius:10px;background:var(--surface,#fff);color:var(--text,#172b43);box-shadow:0 10px 30px #172b4326}
.checkbox-select-panel>input{width:100%;min-width:0;margin:0 0 10px}
.checkbox-select-tools,.checkbox-select-footer{display:flex;align-items:center;justify-content:space-between;gap:8px}
.checkbox-select-tools button,.checkbox-select-footer button{padding:7px 10px;min-height:32px;margin:0;font-size:12px}
.checkbox-select-options{max-height:260px;overflow:auto;margin:8px -4px}
.checkbox-select-options label{display:flex;align-items:center;gap:10px;padding:9px 6px;margin:0;border-radius:5px;cursor:pointer;font-weight:400}
.checkbox-select-options label:hover{background:var(--soft,#eef4ff)}
.checkbox-select-options input{width:16px;height:16px;min-height:16px;margin:0;flex-shrink:0}
.checkbox-select-options span{overflow-wrap:anywhere}
.checkbox-select-options p,.checkbox-select-footer>span{font-size:12px;color:var(--muted,#526580)}
.checkbox-select-footer{padding-top:8px;border-top:1px solid var(--line,#d7e2f1)}
@media(max-width:650px){.checkbox-select-panel{min-width:0}}
</style>
