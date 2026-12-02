<script setup>
import { usePage } from '@inertiajs/vue3';
const page=usePage();
</script>
<template><footer><span>{{page.props.branding.footer_text}}<template v-if="page.props.branding.footer_note"> | {{page.props.branding.footer_note}}</template></span></footer></template>
