import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { fromNow } from '@/shared/time/from-now'
import {
  deleteAllNotifications,
  deleteNotification,
  fetchNotifications,
  fetchNotificationsPage,
  markNotificationsAsRead,
  type NotificationDto,
} from './notifications.api'

export interface NotificationItem extends NotificationDto {
  status: 'ok' | 'error'
  created_at_text: string
}

/** Maps a notification DTO to the item the dropdown lists. */
export function toNotificationItem (item: NotificationDto): NotificationItem {
  return {
    ...item,
    status: item.type.endsWith('_failed') ? 'error' : 'ok',
    created_at_text: fromNow(item.created_at),
  }
}

/**
 * The legacy quirks are kept on purpose and pinned in the tests:
 * `allNotificationsLoaded` is decided from the length before the response (it lags one fetch), an unknown id removes the
 * last item, and delete-all is sent only for a non-empty list.
 */
export const useNotificationsStore = defineStore('notifications', () => {
  const notifications = ref<NotificationDto[]>([])
  const total = ref(0)
  const allNotificationsLoaded = ref(false)

  const items = computed(() => notifications.value.map(item => toNotificationItem(item)))
  const hasUnread = computed(() => notifications.value.some(item => !item.read_at))
  /** Counted against the server total, so a dismiss that leaves fewer than a page listed keeps the older rows reachable. */
  const hasMorePages = computed(() => !allNotificationsLoaded.value && notifications.value.length < total.value)

  // Bumped by `clear()` (sign-out): a response from before it is dropped, so a slow fetch cannot refill the list of the next
  // session. Legacy did not need it (it loaded once per page load); next loads after every sign-in.
  let generation = 0

  async function load () {
    const requestGeneration = generation
    const response = await fetchNotifications()
    if (requestGeneration !== generation) {
      return
    }
    notifications.value = response.data
    total.value = response.meta.total
  }

  function loadNextPage () {
    const numberOfNotifications = notifications.value.length
    const requestGeneration = generation

    // A whole page: after a push or a dismiss `length / 10 + 1` was fractional (2.1), which the API refuses (422), and the
    // rest of the list could not be reached. The page that holds the next unseen row may repeat rows already listed (the
    // push or dismiss moved them), so those are dropped by id.
    void fetchNotificationsPage(Math.floor(numberOfNotifications / 10) + 1).then(response => {
      if (requestGeneration !== generation) {
        return
      }
      const listed = new Set(notifications.value.map(item => String(item.id)))
      notifications.value = notifications.value.concat(response.data.filter(item => !listed.has(String(item.id))))
      total.value = response.meta.total
    }).catch(() => {})

    if (numberOfNotifications >= total.value) {
      allNotificationsLoaded.value = true
    }
  }

  /** The call is sent only when an unread item exists. It names the newest listed item, so one that arrives later stays unread. */
  function readAll () {
    const newest = notifications.value[0]
    if (!newest || !hasUnread.value) {
      return
    }
    const time = new Date().toISOString()
    void markNotificationsAsRead(newest.id).catch(() => {})
    notifications.value = notifications.value.map(item => ({ ...item, read_at: time }))
  }

  /** An unknown id gives `findIndex -1`, and `splice(-1, 1)` removes the last item. */
  function remove (id: string | number) {
    void deleteNotification(id).catch(() => {})
    const index = notifications.value.findIndex(item => String(item.id) === String(id))
    notifications.value.splice(index, 1)
    total.value--
  }

  /** The call is sent only when the list is not empty. */
  function removeAll () {
    const newest = notifications.value[0]
    if (newest) {
      void deleteAllNotifications(newest.id).catch(() => {})
    }
    notifications.value = []
    total.value = 0
  }

  function addNotification (notification: NotificationDto) {
    notifications.value.unshift(notification)
    total.value++
  }

  /**
   * `allNotificationsLoaded` is reset too (legacy never needed to: it loaded once per page load),
   * otherwise a second sign-in without a reload would never page.
   */
  function clear () {
    generation++
    notifications.value = []
    total.value = 0
    allNotificationsLoaded.value = false
  }

  return {
    notifications,
    total,
    allNotificationsLoaded,
    items,
    hasUnread,
    hasMorePages,
    load,
    loadNextPage,
    readAll,
    remove,
    removeAll,
    addNotification,
    clear,
  }
})
