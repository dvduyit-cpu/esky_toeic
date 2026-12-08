<script setup>
import AppFooter from '../Components/AppFooter.vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import AppIcon from '../Components/AppIcon.vue';
import BrandIdentity from '../Components/BrandIdentity.vue';
const page = usePage();
const details = {
 toeic: { icon: 'headphones', eyebrow: 'INTERNATIONAL ENGLISH', headline: 'Achieve your TOEIC goals', tags: ['Listening', 'Reading'], note: 'Questions organized into Parts 1–7.', number: '01' },
 vstep: { icon: 'graduation', eyebrow: 'ENGLISH PROFICIENCY', headline: 'Build confidence in all four skills', tags: ['Listening', 'Reading', 'Writing', 'Speaking'], note: 'A dedicated space for all four skills.', number: '02' },
 course: { icon: 'book', eyebrow: 'COURSE ASSESSMENT', headline: 'Complete your learning journey', tags: ['Multiple choice', 'Written response'], note: 'Subject-based examinations.', number: '03' },
};
</script>
<template>
 <Head title="Welcome to the exam portal" />
 <div class="student-welcome">
  <div class="welcome-ambient" aria-hidden="true"><i/><i/><i/></div>
  <header class="student-public-header"><Link href="/exam/login" class="brand"><BrandIdentity/></Link><div class="student-public-links"><a aria-label="Contact candidate support" v-if="page.props.branding.support_email" :href="'mailto:'+page.props.branding.support_email"><AppIcon name="mail" :size="16"/><span>Candidate support</span></a><a href="/admin/login" class="staff-entry" aria-label="Staff portal"><AppIcon name="users" :size="16"/><span>Staff portal</span><AppIcon name="arrow" :size="15"/></a></div></header>
  <main class="student-landing-main">
   <section class="student-hero" aria-labelledby="welcome-heading"><div class="student-hero-copy"><div class="welcome-kicker"><span class="welcome-live-dot"/> ONLINE EXAM PORTAL</div><h1 id="welcome-heading">Ready for<br/><span>your next step?</span></h1><p>Choose your exam portal, sign in and get started. A focused space to show what you have learned.</p><a href="#exam-options" class="student-main-cta">Choose your exam <AppIcon name="arrow" :size="19"/></a><div class="welcome-trust"><span><AppIcon name="shield" :size="16"/>A dedicated account for each exam portal</span><span><AppIcon name="check" :size="16"/>Answers saved automatically</span></div></div>
    <div class="student-hero-art" aria-hidden="true"><div class="hero-orbit orbit-one"/><div class="hero-orbit orbit-two"/><div class="hero-art-dots"/><div class="exam-preview-ticket"><div class="ticket-top"><span class="ticket-mini-logo"><AppIcon name="graduation" :size="23"/></span><span>YOUR JOURNEY</span><AppIcon name="sparkles" :size="19"/></div><div class="ticket-emblem"><AppIcon name="check" :size="37"/></div><strong>Ready for your exam</strong><p>Show what you have learned with confidence.</p><div class="ticket-progress"><i/><i/><i/></div><div class="ticket-footer"><span>Prepare</span><span>Stay confident</span><span>Get started</span></div></div><div class="hero-floating-label floating-top"><span><AppIcon name="headphones" :size="21"/></span><div><strong>TOEIC & VSTEP</strong><small>Reach your language goals</small></div></div><div class="hero-floating-label floating-bottom"><span><AppIcon name="book" :size="20"/></span><div><strong>Course Exams</strong><small>Get ready for your exam</small></div><AppIcon name="check" :size="17"/></div></div>
   </section>
   <section id="exam-options" class="student-exam-options" aria-labelledby="options-heading"><div class="student-section-heading"><div><div class="eyebrow">START HERE</div><h2 id="options-heading">Which exam would you like to take?</h2></div><span>Use the account assigned to your exam portal.</span></div><div class="student-module-grid"><Link v-for="(module,index) in page.props.modules" :key="module.slug" :href="`/exam/${module.slug}/login`" class="student-module-card" :class="'module-'+module.slug" :style="{'--card-order':index}"><div class="module-card-top"><span class="module-symbol"><AppIcon :name="details[module.slug].icon" :size="30"/></span><span class="module-number">{{details[module.slug].number}}</span></div><div class="module-eyebrow">{{details[module.slug].eyebrow}}</div><h3>{{module.name}}</h3><p>{{details[module.slug].headline}}</p><div class="module-tags"><span v-for="tag in details[module.slug].tags" :key="tag">{{tag}}</span></div><small>{{details[module.slug].note}}</small><div class="module-card-action"><span>Sign in to exam</span><span class="module-action-icon"><AppIcon name="arrow" :size="19"/></span></div></Link></div></section>
   <section class="student-start-guide" aria-label="Steps to take your exam"><div v-for="(step,index) in [{title:'Choose your exam',text:'TOEIC, VSTEP or a course exam.'},{title:'Sign in',text:'Use the account assigned to your exam portal.'},{title:'Check and start',text:'Review your exam date, session and attempt limit.'}]" :key="step.title"><span>{{index+1}}</span><p><strong>{{step.title}}</strong><small>{{step.text}}</small></p><AppIcon v-if="index<2" name="arrow" :size="18"/></div></section>
  </main>
  <AppFooter class="student-public-footer"/>
 </div>
</template>
