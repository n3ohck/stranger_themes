import { createApp } from 'vue';

import App from './App.vue';

/*
 * Pantalla de horarios del mostrador: una sola vista, sin router ni Pinia.
 * La sirve /horarios/{slug} (resources/views/pantalla.blade.php).
 */
createApp(App).mount('#pantalla');
