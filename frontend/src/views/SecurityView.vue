<script setup lang="ts">
import { ref } from 'vue'
import { ElMessage } from 'element-plus'
import { api } from '../api/client'
import { useAuthStore } from '../stores/auth'

const auth = useAuthStore()
const currentPassword = ref('')
const code = ref('')
const secret = ref('')
const otpauthUri = ref('')
const recoveryCodes = ref<string[]>([])
const loading = ref(false)

async function beginSetup(): Promise<void> {
  loading.value = true
  try {
    const { data } = await api.post('/admin/auth/mfa/setup', { current_password: currentPassword.value })
    secret.value = data.secret as string
    otpauthUri.value = data.otpauth_uri as string
    code.value = ''
    ElMessage.success('MFA 密钥已生成，请先在身份验证器中添加。')
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '无法启动 MFA 设置')
  } finally {
    loading.value = false
  }
}

async function confirmSetup(): Promise<void> {
  loading.value = true
  try {
    const { data } = await api.post('/admin/auth/mfa/confirm', { code: code.value })
    recoveryCodes.value = data.recovery_codes as string[]
    secret.value = ''
    otpauthUri.value = ''
    code.value = ''
    currentPassword.value = ''
    ElMessage.success('MFA 已启用，请立即保存恢复码。')
    await auth.loadUser()
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || 'MFA 验证失败')
  } finally {
    loading.value = false
  }
}

async function copyRecoveryCodes(): Promise<void> {
  await navigator.clipboard.writeText(recoveryCodes.value.join('\n'))
  ElMessage.success('恢复码已复制')
}

async function disableMfa(): Promise<void> {
  loading.value = true
  try {
    await api.post('/admin/auth/mfa/disable', {
      current_password: currentPassword.value,
      code: code.value,
    })
    recoveryCodes.value = []
    currentPassword.value = ''
    code.value = ''
    ElMessage.success('MFA 已关闭。')
    await auth.loadUser()
  } catch (error: unknown) {
    const message = (error as { response?: { data?: { message?: string } } }).response?.data?.message
    ElMessage.error(message || '无法关闭 MFA')
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <section class="page-heading">
    <div>
      <div class="eyebrow">ACCOUNT SECURITY</div>
      <h1>账户安全</h1>
      <p>使用身份验证器和一次性恢复码保护管理员账户。</p>
    </div>
    <el-tag :type="auth.user?.mfa_enabled ? 'success' : 'warning'">
      {{ auth.user?.mfa_enabled ? 'MFA 已启用' : 'MFA 未启用' }}
    </el-tag>
  </section>

  <el-card shadow="never" class="panel-card security-card">
    <h3>双重身份验证（TOTP）</h3>
    <p class="security-copy">启用后，登录必须输入动态验证码。请使用支持 TOTP 的身份验证器应用。</p>
    <el-alert v-if="!auth.user?.mfa_enabled" title="平台已启用强制 MFA。完成设置前，其他管理功能将保持锁定。" type="warning" :closable="false" show-icon class="mb-16" />

    <template v-if="!auth.user?.mfa_enabled">
      <el-form label-position="top" class="security-form">
        <el-form-item label="当前登录密码">
          <el-input v-model="currentPassword" type="password" show-password autocomplete="current-password" />
        </el-form-item>
      </el-form>
      <el-button type="primary" :loading="loading" :disabled="currentPassword.length < 1" @click="beginSetup">
        生成 MFA 密钥
      </el-button>

      <div v-if="secret" class="mfa-setup">
        <el-alert title="请在身份验证器中手动添加以下账户密钥" type="warning" :closable="false" />
        <div class="secret-value">{{ secret }}</div>
        <el-input :model-value="otpauthUri" readonly />
        <el-form label-position="top" class="security-form">
          <el-form-item label="输入身份验证器当前显示的 6 位验证码">
            <el-input v-model="code" maxlength="6" inputmode="numeric" autocomplete="one-time-code" />
          </el-form-item>
        </el-form>
        <el-button type="success" :loading="loading" :disabled="code.length !== 6" @click="confirmSetup">
          验证并启用 MFA
        </el-button>
      </div>
    </template>

    <template v-else>
      <el-alert title="此账户已启用 MFA。关闭 MFA 需要当前密码和有效动态码。" type="success" :closable="false" />
      <el-form label-position="top" class="security-form security-form-spaced">
        <el-form-item label="当前登录密码">
          <el-input v-model="currentPassword" type="password" show-password autocomplete="current-password" />
        </el-form-item>
        <el-form-item label="身份验证器验证码">
          <el-input v-model="code" maxlength="6" inputmode="numeric" autocomplete="one-time-code" />
        </el-form-item>
      </el-form>
      <el-button type="danger" plain :loading="loading" :disabled="!currentPassword || code.length !== 6" @click="disableMfa">
        关闭 MFA
      </el-button>
    </template>
  </el-card>

  <el-card v-if="recoveryCodes.length" shadow="never" class="panel-card recovery-card">
    <h3>一次性恢复码</h3>
    <el-alert title="这些恢复码只显示一次。请复制并离线保存；每个恢复码只能使用一次。" type="warning" :closable="false" />
    <div class="recovery-grid">
      <code v-for="item in recoveryCodes" :key="item">{{ item }}</code>
    </div>
    <el-button @click="copyRecoveryCodes">复制全部恢复码</el-button>
  </el-card>
</template>
