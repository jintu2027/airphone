<script setup lang="ts">
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { useAuthStore } from '../stores/auth'

const router = useRouter()
const auth = useAuthStore()
const email = ref('')
const password = ref('')
const loading = ref(false)
const error = ref('')

async function submit(): Promise<void> {
  error.value = ''
  loading.value = true
  try {
    await auth.login(email.value.trim(), password.value)
    await router.replace('/dashboard')
  } catch (e: unknown) {
    const response = (e as { response?: { data?: { message?: string; code?: string } } }).response
    error.value = response?.data?.code === 'MFA_REQUIRED'
      ? '此账户已启用 MFA。请先完成第二因素验证；当前版本尚未开放 MFA 验证流程。'
      : response?.data?.message || '登录失败，请检查账号密码或稍后重试。'
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <main class="login-screen">
    <section class="login-card">
      <div class="login-brand">
        <div class="brand-mark">A</div>
        <span>AIRPHONE</span>
      </div>
      <div class="eyebrow">SECURE ADMINISTRATION</div>
      <h1>欢迎回来</h1>
      <p class="login-subtitle">登录 Airphone 平台管理控制台</p>
      <el-alert v-if="error" :title="error" type="error" :closable="false" show-icon class="login-error" />
      <el-form label-position="top" @submit.prevent="submit">
        <el-form-item label="管理员邮箱">
          <el-input v-model="email" size="large" type="email" autocomplete="username" placeholder="admin@example.com" />
        </el-form-item>
        <el-form-item label="登录密码">
          <el-input v-model="password" size="large" type="password" show-password autocomplete="current-password" placeholder="请输入密码" @keyup.enter="submit" />
        </el-form-item>
        <el-button type="primary" size="large" class="login-submit" :loading="loading" :disabled="!email || !password" @click="submit">
          安全登录
        </el-button>
      </el-form>
      <div class="login-foot">账号由平台管理员通过服务器命令创建，不开放公开注册。</div>
    </section>
  </main>
</template>
