<script setup lang="ts">
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { useAuthStore } from '../stores/auth'

const router = useRouter()
const auth = useAuthStore()
const email = ref('')
const password = ref('')
const mfaCode = ref('')
const challengeToken = ref('')
const loading = ref(false)
const error = ref('')

async function submit(): Promise<void> {
  error.value = ''
  loading.value = true
  try {
    const result = await auth.login(email.value.trim(), password.value)
    if (result.requiresMfa && result.challengeToken) {
      challengeToken.value = result.challengeToken
      return
    }
    await router.replace(auth.user?.mfa_enabled ? '/dashboard' : '/security')
  } catch (e: unknown) {
    const response = (e as { response?: { data?: { message?: string } } }).response
    error.value = response?.data?.message || '登录失败，请检查账号密码或稍后重试。'
  } finally {
    loading.value = false
  }
}

async function verifyMfa(): Promise<void> {
  error.value = ''
  loading.value = true
  try {
    await auth.verifyMfa(challengeToken.value, mfaCode.value.trim())
    await router.replace('/dashboard')
  } catch (e: unknown) {
    const response = (e as { response?: { data?: { message?: string } } }).response
    error.value = response?.data?.message || 'MFA 验证失败，请重新输入验证码。'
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
      <h1>{{ challengeToken ? '双重身份验证' : '欢迎回来' }}</h1>
      <p class="login-subtitle">
        {{ challengeToken ? '请输入身份验证器中的 6 位动态验证码或一次性恢复码。' : '登录 Airphone 平台管理控制台' }}
      </p>
      <el-alert v-if="error" :title="error" type="error" :closable="false" show-icon class="login-error" />
      <el-form v-if="!challengeToken" label-position="top" @submit.prevent="submit">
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
      <el-form v-else label-position="top" @submit.prevent="verifyMfa">
        <el-form-item label="身份验证码">
          <el-input v-model="mfaCode" size="large" maxlength="20" autocomplete="one-time-code" placeholder="6 位动态码或恢复码" @keyup.enter="verifyMfa" />
        </el-form-item>
        <el-button type="primary" size="large" class="login-submit" :loading="loading" :disabled="mfaCode.trim().length < 6" @click="verifyMfa">
          验证并登录
        </el-button>
        <el-button class="login-submit" text @click="challengeToken = ''; mfaCode = ''; error = ''">返回账号登录</el-button>
      </el-form>
      <div class="login-foot">账号由平台管理员通过服务器命令创建，不开放公开注册。</div>
    </section>
  </main>
</template>
