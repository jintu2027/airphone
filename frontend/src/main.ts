import { createApp } from 'vue'
import { createPinia } from 'pinia'
import ElementPlus from 'element-plus'
import {
  ChatDotRound,
  DataLine,
  Expand,
  Fold,
  OfficeBuilding,
} from '@element-plus/icons-vue'
import 'element-plus/dist/index.css'
import './styles.css'
import App from './App.vue'
import router from './router'

const app = createApp(App)
app.use(createPinia()).use(router).use(ElementPlus)
app.component('ChatDotRound', ChatDotRound)
app.component('DataLine', DataLine)
app.component('Expand', Expand)
app.component('Fold', Fold)
app.component('OfficeBuilding', OfficeBuilding)
app.mount('#app')
