<template>
    <section class="toeic-listening-directions" lang="en" aria-label="Listening test directions">
        <h2>LISTENING TEST</h2>
        <p>In the Listening test, you will be asked to demonstrate how well you understand spoken English. The entire Listening test will last approximately 45 minutes. There are four parts, and directions are given for each part. You must mark your answers on the separate answer sheet.</p>
        <h3>PART 1</h3>
        <p>Directions: For each question in this part, you will hear four statements about a picture in your test book. When you hear the statements, you must select the one statement that best describes what you see in the picture. The statements will be spoken only one time.</p>
        <p>Example Question:</p>
        <figure>
            <img :src="'/images/toeic/listening-example.webp'" alt="Two women sitting at a table with an open book." width="1800" height="1266"/>
            <figcaption>Statement (C), "They're sitting at a table," is the best description of the picture, so you should select answer (C).</figcaption>
        </figure>
        <p class="toeic-online-note">For this online test, select your answers directly on the exam screen.</p>
    </section>
</template>

<style scoped>
.toeic-listening-directions{max-width:760px;margin:0 auto;font-family:Georgia,"Times New Roman",serif;line-height:1.6}
.toeic-listening-directions h2{font-family:inherit;font-size:18px;font-weight:400;margin-bottom:4px}
.toeic-listening-directions h3{font-size:20px;color:var(--primary,#315e99);margin:24px 0 0}
.toeic-listening-directions p{margin-bottom:16px;line-height:1.6}
.toeic-listening-directions figure{margin:0}
.toeic-listening-directions img{display:block;max-width:100%;width:520px;height:auto}
.toeic-listening-directions figcaption{font-style:italic;margin-top:16px}
.toeic-online-note{margin-top:20px;font-family:Inter,"Segoe UI",sans-serif;font-size:13px}
</style>
