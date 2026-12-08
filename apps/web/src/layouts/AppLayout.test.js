// @vitest-environment happy-dom
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import AppLayout from './AppLayout.vue'
import { createPinia, setActivePinia } from 'pinia'
import { createRouter, createWebHistory } from 'vue-router'
import { useNotificationStore } from '@/stores/notification'
import { useAuthStore } from '@/stores/auth'

const dummy = { template: '<div>Page</div>' }
const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/', component: dummy, meta: { title: 'Dashboard' } },
    { path: '/dashboard', component: dummy },
    { path: '/reimbursements', component: dummy },
    { path: '/cash-advances', component: dummy },
    { path: '/liquidations', component: dummy },
    { path: '/my-expense', component: dummy },
    { path: '/payout', component: dummy },
    { path: '/expenses', component: dummy, meta: { title: 'Expenses' } },
    { path: '/profile', component: dummy, meta: { title: 'My Profile', hideSidebar: true } },
  ]
})

describe('AppLayout Navigation Chrome', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
      ok: true,
      json: async () => ({ unread_count: 0, data: [] })
    }))
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('renders sidebar with canonical background Brand Primary #252578', async () => {
    const wrapper = mount(AppLayout, {
      global: { plugins: [router] }
    })
    const aside = wrapper.find('aside')
    expect(aside.exists()).toBe(true)
    expect(aside.classes()).toContain('bg-primary')
  })

  it('renders top header without duplicated page title and keeps controls', async () => {
    await router.push('/')
    const wrapper = mount(AppLayout, {
      global: { plugins: [router] }
    })
    expect(wrapper.find('header').exists()).toBe(true)
    expect(wrapper.find('header').classes()).toContain('shadow-sm')
    expect(wrapper.find('header h1').exists()).toBe(false)
    expect(wrapper.find('header #notif-bell').exists()).toBe(true)
  })

  it('renders bottom sidebar footer with Logout action button and label', () => {
    const wrapper = mount(AppLayout, {
      global: { plugins: [router] }
    })
    const logoutBtn = wrapper.find('[data-testid="sidebar-logout-btn"]')
    expect(logoutBtn.exists()).toBe(true)
    expect(logoutBtn.text()).toContain('Logout')
  })

  it('renders toggle button inside sidebar and collapses/expands sidebar on click', async () => {
    const wrapper = mount(AppLayout, {
      global: { plugins: [router] }
    })
    const aside = wrapper.find('aside')
    const toggleBtn = aside.find('[data-testid="sidebar-toggle-btn"]')
    expect(toggleBtn.exists()).toBe(true)
    expect(aside.classes()).toContain('w-[260px]')

    await toggleBtn.trigger('click')
    expect(aside.classes()).toContain('w-[70px]')

    await toggleBtn.trigger('click')
    expect(aside.classes()).toContain('w-[260px]')
  })

  it('keeps a mobile-only toggle in the header to open the off-canvas drawer', async () => {
    const wrapper = mount(AppLayout, {
      global: { plugins: [router] }
    })
    const headerToggle = wrapper.find('header [data-testid="mobile-sidebar-toggle-btn"]')
    const aside = wrapper.find('aside')
    expect(headerToggle.exists()).toBe(true)
    expect(headerToggle.classes()).toContain('lg:hidden')
    expect(aside.classes()).toContain('-translate-x-full')

    await headerToggle.trigger('click')
    expect(aside.classes()).toContain('translate-x-0')

    await aside.find('[data-testid="sidebar-toggle-btn"]').trigger('click')
    expect(aside.classes()).toContain('-translate-x-full')
  })

  it('handles notification count badge rendering and caps at 99+', async () => {
    const notifStore = useNotificationStore()
    const wrapper = mount(AppLayout, {
      global: { plugins: [router] }
    })

    // When unreadCount === 0, badge should not exist
    expect(wrapper.find('[data-testid="notif-badge"]').exists()).toBe(false)

    // When unreadCount is 1
    notifStore.alerts = [{ id: 1, read: false }]
    await wrapper.vm.$nextTick()
    const badge = wrapper.find('[data-testid="notif-badge"]')
    expect(badge.exists()).toBe(true)
    expect(badge.text()).toBe('1')
    expect(badge.classes()).toContain('bg-secondary')
    expect(badge.classes()).toContain('rounded-full')
    expect(badge.classes()).toContain('min-w-[18px]')
    expect(badge.classes()).toContain('h-[18px]')

    // When unreadCount > 99
    notifStore.alerts = Array.from({ length: 105 }, (_, i) => ({ id: i + 1, read: false }))
    await wrapper.vm.$nextTick()
    expect(wrapper.find('[data-testid="notif-badge"]').text()).toBe('99+')
  })

  it('renders sidebar branding lockup as a link redirecting to /dashboard', () => {
    const wrapper = mount(AppLayout, {
      global: { plugins: [router] }
    })
    const brandLink = wrapper.find('[data-testid="sidebar-brand-link"]')
    expect(brandLink.exists()).toBe(true)
    expect(brandLink.attributes('href')).toBe('/dashboard')
    expect(brandLink.find('img').exists()).toBe(true)
    expect(brandLink.text()).toContain('SMART EXPENSE')
  })

  it('hides sidebar when on /profile route', async () => {
    await router.push('/profile')
    const wrapper = mount(AppLayout, {
      global: { plugins: [router] }
    })
    expect(wrapper.find('aside').exists()).toBe(false)
  })

  it('renders Back to Hub instead of Logout in the profile dropdown and navigates to auth hub', async () => {
    const authStore = useAuthStore()
    const redirectSpy = vi.spyOn(authStore, 'redirectToHub').mockImplementation(() => {})

    const wrapper = mount(AppLayout, {
      global: {
        plugins: [router],
        stubs: {
          DropdownMenu: { template: '<div><slot /></div>' },
          DropdownMenuTrigger: { template: '<div><slot /></div>' },
          DropdownMenuContent: { template: '<div data-testid="profile-dropdown-content"><slot /></div>' },
          DropdownMenuSeparator: { template: '<hr />' },
          DropdownMenuItem: {
            props: ['disabled'],
            emits: ['select'],
            template: '<button type="button" v-bind="$attrs" @click="$emit(\'select\')"><slot /></button>',
          },
        },
      },
    })

    const dropdown = wrapper.find('[data-testid="profile-dropdown-content"]')
    const backToHubItem = dropdown.find('[data-testid="menu-back-to-hub"]')

    expect(backToHubItem.exists()).toBe(true)
    expect(backToHubItem.text()).toContain('Back to Hub')
    expect(dropdown.text()).not.toContain('Logout')

    await backToHubItem.trigger('click')
    expect(redirectSpy).toHaveBeenCalledTimes(1)
  })

  it('asks for confirmation before logging out and cancels cleanly without calling auth.logout', async () => {
    await router.push('/dashboard')
    const authStore = useAuthStore()
    const logoutSpy = vi.spyOn(authStore, 'logout').mockImplementation(() => {})

    const wrapper = mount(AppLayout, {
      global: {
        plugins: [router],
        stubs: {
          BaseModal: {
            props: ['isOpen'],
            template: '<div v-if="isOpen" data-testid="logout-confirm-modal"><slot /></div>',
          },
        },
      },
    })

    expect(wrapper.find('[data-testid="logout-confirm-modal"]').exists()).toBe(false)

    await wrapper.find('[data-testid="sidebar-logout-btn"]').trigger('click')

    const modal = wrapper.find('[data-testid="logout-confirm-modal"]')
    expect(modal.exists()).toBe(true)
    expect(modal.text()).toContain('Are you sure you want to logout?')
    expect(logoutSpy).not.toHaveBeenCalled()

    const cancelBtn = modal.findAll('button').find((b) => b.text().trim() === 'Cancel')
    expect(cancelBtn).toBeDefined()
    await cancelBtn.trigger('click')

    expect(wrapper.find('[data-testid="logout-confirm-modal"]').exists()).toBe(false)
    expect(logoutSpy).not.toHaveBeenCalled()
  })

  it('calls auth.logout when the user confirms logout in the modal', async () => {
    await router.push('/dashboard')
    const authStore = useAuthStore()
    const logoutSpy = vi.spyOn(authStore, 'logout').mockImplementation(() => {})

    const wrapper = mount(AppLayout, {
      global: {
        plugins: [router],
        stubs: {
          BaseModal: {
            props: ['isOpen'],
            template: '<div v-if="isOpen" data-testid="logout-confirm-modal"><slot /></div>',
          },
        },
      },
    })

    await wrapper.find('[data-testid="sidebar-logout-btn"]').trigger('click')

    const modal = wrapper.find('[data-testid="logout-confirm-modal"]')
    const confirmBtn = modal.findAll('button').find((b) => b.text().trim() === 'Logout')
    expect(confirmBtn).toBeDefined()
    await confirmBtn.trigger('click')

    expect(logoutSpy).toHaveBeenCalledTimes(1)
  })
})
