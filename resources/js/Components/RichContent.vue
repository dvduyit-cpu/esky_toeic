<script setup>
import { computed } from 'vue';
import { safeRichText } from '../rich-text';
const props = defineProps({ value: String });
const html = computed(() => safeRichText(props.value));
</script>
<template><div class="rich-content" v-html="html"/></template>
