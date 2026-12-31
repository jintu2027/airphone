import { createApp } from 'vue'
import { createPinia } from 'pinia'
import ElementPlus from 'element-plus'
import {
  ChatDotRound,
  DataLine,
  Document,
  Expand,
  Fold,
  Lock,
  Money,
  OfficeBuilding,
  UserFilled,
} from '@element-plus/icons-vue'
import 'element-plus/dist/index.css'
import './styles.css'
import App from './App.vue'
import router from './router'

const app = createApp(App)
app.use(createPinia()).use(router).use(ElementPlus)
app.component('ChatDotRound', ChatDotRound)
app.component('DataLine', DataLine)
app.component('Document', Document)
app.component('Expand', Expand)
app.component('Fold', Fold)
app.component('Lock', Lock)
app.component('Money', Money)
app.component('OfficeBuilding', OfficeBuilding)
app.component('UserFilled', UserFilled)
app.mount('#app')
