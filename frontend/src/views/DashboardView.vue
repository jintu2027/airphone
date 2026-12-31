<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { getHealth, type HealthResponse } from '../api/client'

const health = ref<HealthResponse | null>(null)
const loading = ref(true)
const error = ref('')
onMounted(async () => {
  try {
    health.value = await getHealth()
  } catch {
    error.value = '无法连接 API，请确认后端服务已启动并配置正确的 API 地址。'
  } finally {
    loading.value = false
  }
})
</script>

<template>
  <section class="page-heading">
    <div>
      <div class="eyebrow">OVERVIEW</div>
      <h1>平台总览</h1>
      <p>查看 Airphone 平台服务状态与核心模块。</p>
    </div>
    <el-tag type="warning" effect="light">开发预览</el-tag>
  </section>

  <el-alert
    v-if="error"
    :title="error"
    type="error"
    :closable="false"
    show-icon
    class="mb-20"
  />

  <div class="stats-grid">
    <el-card shadow="never" class="stat-card">
      <div class="stat-label">平台 API</div>
      <div class="stat-value">
        <el-skeleton v-if="loading" :rows="1" animated />
        <template v-else>{{ health?.status === 'ok' ? '正常' : '待连接' }}</template>
      </div>
      <div class="stat-foot"><span class="status-dot"></span> Laravel 12 服务检测</div>
    </el-card>
    <el-card shadow="never" class="stat-card">
      <div class="stat-label">租户管理</div>
      <div class="stat-value">待接入</div>
      <div class="stat-foot">认证与租户隔离开发中</div>
    </el-card>
    <el-card shadow="never" class="stat-card">
      <div class="stat-label">Telegram Bot</div>
      <div class="stat-value">待接入</div>
      <div class="stat-foot">Bot 管理 API 尚未开放</div>
    </el-card>
  </div>

  <el-card shadow="never" class="panel-card">
    <template #header>
      <div class="panel-title">服务连接</div>
    </template>
    <el-descriptions :column="1" border>
      <el-descriptions-item label="服务名称">{{ health?.service || '—' }}</el-descriptions-item>
      <el-descriptions-item label="框架版本">{{ health?.framework || '—' }}</el-descriptions-item>
      <el-descriptions-item label="健康状态">
        <el-tag v-if="health?.status === 'ok'" type="success">正常</el-tag>
        <el-tag v-else type="info">未验证</el-tag>
      </el-descriptions-item>
    </el-descriptions>
  </el-card>
</template>
