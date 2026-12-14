<script setup>
import { computed } from 'vue';
import { safeRichText, withoutQuestionNumber } from '../rich-text';
const props = defineProps({ value: String, stripQuestionNumber: Boolean });
const html = computed(() => {
 const content = safeRichText(props.value);
 return props.stripQuestionNumber ? withoutQuestionNumber(content) : content;
});
</script>
<template><div class="rich-content" v-html="html"/></template>
