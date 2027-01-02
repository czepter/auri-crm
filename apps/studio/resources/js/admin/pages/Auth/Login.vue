<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { Eye, EyeOff } from 'lucide-vue-next'
import { Field } from '@/ui/field'
import AuthLayout from '@/admin/layouts/AuthLayout.vue'
import { Link, router, useForm, usePage } from '@inertiajs/vue3'
import { useI18n } from 'vue-i18n'
import { Button } from '@/ui/button'
import { Checkbox } from '@/ui/checkbox'
import { Input } from '@/ui/input'
import { InputGroup, InputGroupInput } from '@/ui/input-group'
import { Label } from '@/ui/label'
import { xsrfHeader } from '@/admin/lib/multipartUpload'
import { ceremonyCancelled, passkeysSupported } from '@/admin/lib/passkey'

// Only ever true in local. The server decides; the button cannot talk itself
// into existence.
defineProps<{ devLogin?: boolean }>()

const form = useForm({ email: '', password: '', remember: false })

// Nur die Anzeige, nie der gespeicherte Wert: das Feld bleibt ein Passwortfeld
// für den Passwortmanager, solange niemand es aufdeckt.
const revealed = ref(false)

const { t } = useI18n()
const status = computed(() => usePage().props.flash?.status)
const passkeyForm = useForm({ credential: '' })
const passkeys = ref(false)
const busy = ref(false)
onMounted(() => { passkeys.value = passkeysSupported() })

async function signInWithPasskey() {
  busy.value = true
  passkeyForm.clearErrors()

  try {
    const response = await fetch('/login/passkey/optionen', {
      method: 'POST',
      headers: { Accept: 'application/json', ...xsrfHeader() },
      credentials: 'same-origin',
    })

    if (!response.ok) {
      throw new Error(String(response.status))
    }

    const credential = (await navigator.credentials.get({
      publicKey: PublicKeyCredential.parseRequestOptionsFromJSON(await response.json()),
    })) as PublicKeyCredential

    passkeyForm.transform(() => ({ credential: JSON.stringify(credential.toJSON()) })).post('/login/passkey')
  } catch (error) {
    if (!ceremonyCancelled(error)) {
      passkeyForm.setError('credential', t('auth.passkeyFailed'))
    }
  } finally {
    busy.value = false
  }
}

function submit() {
  form.post('/login', { onFinish: () => form.reset('password') })
}
</script>

<template>
  <!-- No sidebar: there is no navigation available to someone not signed in. -->
  <AuthLayout :title="$t('auth.signInTitle')">
    <p v-if="status" role="status" class="mb-4 text-small">{{ status }}</p>

    <form @submit.prevent="submit">
      <p v-if="form.errors.email || passkeyForm.errors.credential" class="mb-4 mt-2 flex items-center rounded-[7px] bg-late-bg bg-icon-alert bg-[length:13px_13px] bg-[position:9px_center] bg-no-repeat py-2 pr-2 pl-6 text-small  font-semibold text-destructive">
        {{ form.errors.email || passkeyForm.errors.credential }}
      </p>

      <Field class="mb-6">
        <Label for="email">{{ $t('auth.email') }}</Label>
        <Input
          id="email"
          v-model="form.email"
          type="email"
          autocomplete="username"
          required />
      </Field>

      <Field class="mb-4">
        <Label for="password">{{ $t('auth.password') }}</Label>
        <InputGroup>
          <InputGroupInput
            id="password"
            v-model="form.password"
            :type="revealed ? 'text' : 'password'"
            autocomplete="current-password"
            required />
          <button
            class="flex cursor-pointer items-center border-0 bg-transparent px-3 py-2 text-faint hover:text-muted-foreground"
            type="button"
            :aria-label="revealed ? $t('auth.hidePassword') : $t('auth.showPassword')"
            :aria-pressed="revealed"
            @click="revealed = !revealed"
          >
            <EyeOff v-if="revealed" class="size-4" />
            <Eye v-else class="size-4" />
          </button>
        </InputGroup>
      </Field>

      <div class="mb-6 flex items-center gap-2">
        <Checkbox id="remember" v-model="form.remember" />
        <Label for="remember" variant="inline">{{ $t('auth.remember') }}</Label>
      </div>

      <Button type="submit" class="w-full justify-center" :disabled="form.processing">
        {{ $t('auth.signIn') }}
      </Button>
    </form>

    <Button v-if="passkeys" type="button" variant="outline" class="mt-4 w-full justify-center" :disabled="busy || passkeyForm.processing" @click="signInWithPasskey">
      {{ $t('auth.passkeySignIn') }}
    </Button>

    <p class="mt-4 text-center">
      <Button :as="Link" variant="ghost" href="/passwort/vergessen">{{ $t('auth.forgot') }}</Button>
    </p>

    <div v-if="devLogin" class="mt-6 border-t border-border pt-4">
      <Button variant="outline"
        type="button"
        class="w-full p-2"
        @click="router.post('/dev-login')"
      >
        {{ $t('auth.devLogin') }}
      </Button>
      <p class="mt-2 text-center text-small  text-faint">
        {{ $t('auth.devLoginHint') }}
      </p>
    </div>
  </AuthLayout>
</template>
