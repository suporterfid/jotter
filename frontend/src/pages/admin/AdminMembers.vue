<template>
  <div data-testid="admin-members">
    <p v-if="error" class="settings-alert settings-alert-error" role="alert" data-testid="admin-error">{{ error }}</p>

    <section class="settings-section" aria-labelledby="admin-members-heading">
      <h2 id="admin-members-heading" class="settings-section-title">{{ t('adminPanel.workspaceMembers') }}</h2>
      <div class="settings-field">
        <label class="settings-label" for="admin-members-ws">{{ t('adminPanel.workspaceLabel') }}</label>
        <select id="admin-members-ws" v-model.number="selectedWsId" class="settings-select" data-testid="admin-members-workspace" @change="fetchMembers">
          <option v-for="ws in workspaces" :key="ws.id" :value="ws.id">{{ ws.name }}</option>
        </select>
      </div>
    </section>

    <template v-if="selectedWsId">
      <section class="settings-section" aria-labelledby="admin-members-list-heading">
        <h2 id="admin-members-list-heading" class="settings-section-title visually-hidden">{{ t('adminPanel.membersList') }}</h2>
        <p v-if="membersLoaded && members.length === 0" class="data-empty">{{ t('adminPanel.noMembers') }}</p>
        <table v-else class="data-table" data-testid="admin-members-table">
          <thead>
            <tr>
              <th scope="col">{{ t('adminPanel.subjectColumn') }}</th>
              <th scope="col">{{ t('adminPanel.roleColumn') }}</th>
              <th scope="col" class="data-actions"><span class="visually-hidden">{{ t('adminPanel.actionsColumn') }}</span></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="m in members" :key="m.id" :data-testid="`admin-member-${m.id}`">
              <td :data-label="t('adminPanel.subjectColumn')"><strong>{{ m.subject_id }}</strong></td>
              <td :data-label="t('adminPanel.roleColumn')">{{ roleLabel(m.role) }}</td>
              <td class="data-actions">
                <button class="btn-danger btn-small" :disabled="loading" :data-testid="`admin-member-revoke-${m.id}`" @click="revokeMember(m.id)">{{ t('adminPanel.revoke') }}</button>
              </td>
            </tr>
          </tbody>
        </table>
      </section>

      <section class="settings-section" aria-labelledby="admin-members-grant-heading">
        <h2 id="admin-members-grant-heading" class="settings-section-title">{{ t('adminPanel.grantAccess') }}</h2>
        <form class="settings-form" data-testid="admin-grant-member-form" @submit.prevent="grantMember">
          <div class="settings-field">
            <label class="settings-label" for="admin-member-subject">{{ t('adminPanel.subjectIdLabel') }}</label>
            <input id="admin-member-subject" v-model="newMember.subject_id" class="settings-input" :placeholder="t('adminPanel.subjectIdPlaceholder')" data-testid="admin-member-subject" required />
          </div>
          <div class="settings-field">
            <label class="settings-label" for="admin-member-role">{{ t('adminPanel.roleColumn') }}</label>
            <select id="admin-member-role" v-model="newMember.role" class="settings-select" data-testid="admin-member-role">
              <option v-for="role in ROLES" :key="role" :value="role">{{ roleLabel(role) }}</option>
            </select>
          </div>
          <div class="settings-actions">
            <button type="submit" class="btn-primary" :disabled="loading" data-testid="admin-member-submit">{{ t('adminPanel.grantAccess') }}</button>
          </div>
        </form>
      </section>
    </template>
  </div>
</template>

<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api } from '../../services/api'
import { extractErrorMessage } from './adminContext'

// Administration › Members, /admin/members (#482).
const ROLES = ['owner', 'admin', 'editor', 'viewer'] as const
interface MemberRow { id: number; subject_id: string; role: string }

const { t } = useI18n()
const error = ref('')
const loading = ref(false)
const workspaces = ref<Array<{ id: number; name: string }>>([])
const selectedWsId = ref<number | null>(null)
const members = ref<MemberRow[]>([])
const membersLoaded = ref(false)
const newMember = ref({ subject_id: '', role: 'editor' })

function roleLabel(role: string): string {
  const key = `adminPanel.role${role.charAt(0).toUpperCase()}${role.slice(1)}`
  return ROLES.includes(role as typeof ROLES[number]) ? t(key) : role
}

async function fetchWorkspaces() {
  try {
    const response = await api.get<{ data: Array<{ id: number; name: string }> }>('/workspaces')
    workspaces.value = response.data.data || []
    if (workspaces.value.length && !selectedWsId.value) {
      selectedWsId.value = workspaces.value[0].id
      await fetchMembers()
    }
  } catch (e) {
    error.value = extractErrorMessage(e, t('adminPanel.failedLoadWorkspaces'))
  }
}

async function fetchMembers() {
  if (!selectedWsId.value) return
  membersLoaded.value = false
  try {
    const response = await api.get<{ data: MemberRow[] }>(`/admin/workspaces/${selectedWsId.value}/members`)
    members.value = response.data.data || []
  } catch (e) {
    error.value = extractErrorMessage(e, t('adminPanel.failedLoadMembers'))
  } finally {
    membersLoaded.value = true
  }
}

async function grantMember() {
  if (!selectedWsId.value) return
  loading.value = true
  error.value = ''
  try {
    await api.post(`/admin/workspaces/${selectedWsId.value}/members`, newMember.value)
    newMember.value = { subject_id: '', role: 'editor' }
    await fetchMembers()
  } catch (e) {
    error.value = extractErrorMessage(e, t('adminPanel.failedGrantAccess'))
  } finally {
    loading.value = false
  }
}

async function revokeMember(id: number) {
  if (!selectedWsId.value) return
  loading.value = true
  error.value = ''
  try {
    await api.delete(`/admin/workspaces/${selectedWsId.value}/members/${id}`)
    await fetchMembers()
  } catch (e) {
    error.value = extractErrorMessage(e, t('adminPanel.failedRevokeAccess'))
  } finally {
    loading.value = false
  }
}

onMounted(fetchWorkspaces)
</script>

<style scoped src="../page-forms.css"></style>
