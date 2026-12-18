<script setup lang="ts">
/** The mark of the app in the color of the text around it. "go run ./build/icons" draws the file. */
import mark from '../assets/mark.svg?raw';
</script>

<template>
    <span class="mark" aria-hidden="true" v-html="mark" />
</template>
