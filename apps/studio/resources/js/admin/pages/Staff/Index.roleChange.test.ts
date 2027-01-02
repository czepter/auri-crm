// @vitest-environment happy-dom
import { createApp, defineComponent, h, inject, nextTick, provide } from 'vue'
import { createI18n } from 'vue-i18n'
import { afterEach, describe, expect, it, vi } from 'vitest'
import de from '@/locales/de.json'
import Index from './Index.vue'
import meta from './Index.stories'

const patch = vi.hoisted(() => vi.fn())

vi.mock('@inertiajs/vue3', async () => {
  const inertia = await import('../../../../../.storybook/inertia')
  inertia.setPage({}, '/team')

  return {
    ...inertia,
    useForm: (data: Record<string, unknown>) => {
      const form = inertia.useForm(data)
      let transformer = (payload: Record<string, unknown>) => payload
      return Object.assign(form, {
        transform: (fn: (payload: Record<string, unknown>) => Record<string, unknown>) => {
          transformer = fn
          return form
        },
        patch: (url: string, options: { onSuccess?: () => void } = {}) => {
          patch(url, transformer(form.data()))
          transformer = (payload) => payload
          options.onSuccess?.()
        },
      })
    },
  }
})

vi.mock('@/admin/layouts/AdminLayout.vue', () => ({
  default: { template: '<div data-admin-layout><slot /></div>' },
}))

vi.mock('@/ui/dropdown-menu', () => ({
  DropdownMenu: { template: '<div data-dropdown><slot /></div>' },
  DropdownMenuTrigger: { props: { asChild: Boolean }, template: '<slot />' },
  DropdownMenuContent: { template: '<div data-dropdown-content><slot /></div>' },
  DropdownMenuItem: {
    emits: ['select'],
    template: '<button type="button" data-dropdown-item @click="$emit(\'select\')"><slot /></button>',
  },
}))

vi.mock('@/ui/select', () => ({
  Select: defineComponent({
    props: { modelValue: { type: String, default: '' } },
    emits: ['update:modelValue'],
    setup(props, { emit, slots }) {
      provide('selectRole', (value: string) => emit('update:modelValue', value))
      return () => h('div', { 'data-select': '', 'data-value': props.modelValue }, slots.default?.())
    },
  }),
  SelectTrigger: { template: '<div data-select-trigger><slot /></div>' },
  SelectValue: { template: '<span />' },
  SelectContent: { template: '<div data-select-content><slot /></div>' },
  SelectItem: defineComponent({
    props: { value: { type: String, required: true } },
    setup(props, { slots }) {
      const selectRole = inject<(value: string) => void>('selectRole')
      return () => h('button', {
        type: 'button',
        'data-select-option': props.value,
        onClick: () => selectRole?.(props.value),
      }, slots.default?.())
    },
  }),
}))

const settle = async () => {
  await nextTick()
  await new Promise((resolve) => setTimeout(resolve, 0))
  await nextTick()
}

const mounted: Array<{ app: ReturnType<typeof createApp>; root: HTMLElement }> = []

afterEach(() => {
  for (const entry of mounted.splice(0)) {
    entry.app.unmount()
    entry.root.remove()
  }
  document.body.innerHTML = ''
  patch.mockClear()
})

async function mountTeam() {
  const root = document.body.appendChild(document.createElement('div'))
  const staff = [
    ...meta.args!.staff!,
    {
      id: 'u3',
      isSelf: false,
      name: 'Lea Sommer',
      email: 'lea@atelier-nordlicht.de',
      role: 'admin',
      roleLabel: 'Admin',
      mfaConfirmed: true,
      transferable: false,
      canChangeRole: true,
    },
  ]

  const app = createApp({
    render: () => h(Index, {
      ...meta.args!,
      staff,
    } as never),
  })
  app.use(createI18n({ legacy: false, locale: 'de', messages: { de } }))
  app.mount(root)
  mounted.push({ app, root })
  await settle()
  return root
}

async function openRoleDialogFor(root: HTMLElement, memberName: string) {
  const rows = [...root.querySelectorAll('section')].flatMap((section) => [...section.children])
  const row = rows.find((el) => el.textContent?.includes(memberName))!
  const item = [...row.querySelectorAll<HTMLButtonElement>('[data-dropdown-item]')]
    .find((btn) => btn.textContent?.trim() === de.team.changeRole)!
  item.click()
  await settle()
}

function roleDialog() {
  const dialog = document.querySelector<HTMLElement>('[role="dialog"]')!
  const form = dialog.querySelector<HTMLFormElement>('#team-role-form')!
  const saveButton = [...dialog.querySelectorAll<HTMLButtonElement>('button')]
    .find((btn) => btn.textContent?.trim() === de.team.changeRoleSave)!
  const selectRole = async (value: string) => {
    dialog.querySelector<HTMLButtonElement>(`[data-select-option="${value}"]`)!.click()
    await settle()
  }
  const passwordInput = () => dialog.querySelector<HTMLInputElement>('#role-current-password')

  return { dialog, form, saveButton, selectRole, passwordInput }
}

describe('Staff/Index role change dialog', () => {
  it('disables save and blocks submit while an admin member keeps role admin', async () => {
    const root = await mountTeam()
    await openRoleDialogFor(root, 'Lea Sommer')

    const { form, saveButton, selectRole, passwordInput } = roleDialog()

    expect(passwordInput()).toBeNull()
    expect(saveButton.disabled).toBe(true)

    form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()
    expect(patch).not.toHaveBeenCalled()

    await selectRole('manager')
    expect(passwordInput()).toBeNull()
    expect(saveButton.disabled).toBe(false)

    form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()
    expect(patch).toHaveBeenCalledOnce()
    expect(patch).toHaveBeenCalledWith('/team/u3/rolle', { role: 'manager' })
  })

  it('disables save when a non-admin role is unchanged and re-enables on change', async () => {
    const root = await mountTeam()
    await openRoleDialogFor(root, 'Marie Ohlsen')

    const { form, saveButton, selectRole, passwordInput } = roleDialog()

    expect(passwordInput()).toBeNull()
    expect(saveButton.disabled).toBe(true)

    form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
    await settle()
    expect(patch).not.toHaveBeenCalled()

    await selectRole('admin')
    expect(passwordInput()).not.toBeNull()
    expect(saveButton.disabled).toBe(false)

    await selectRole('contributor')
    expect(passwordInput()).toBeNull()
    expect(saveButton.disabled).toBe(true)
  })
})
