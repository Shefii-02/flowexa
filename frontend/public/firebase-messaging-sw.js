/* Teamzo service worker — one worker for the whole origin (a scope can only have one), so it does both jobs:
   1. Firebase Cloud Messaging: shows push notifications while the tab is closed/background.
   2. PWA: NO offline caching of the app — it only keeps /offline.html so a page load with no network shows the offline screen. */
importScripts('https://www.gstatic.com/firebasejs/10.12.2/firebase-app-compat.js')
importScripts('https://www.gstatic.com/firebasejs/10.12.2/firebase-messaging-compat.js')

firebase.initializeApp({
  apiKey: 'AIzaSyDLrWg_GETKUNykUEpS1CW-fNe518npiF8',
  authDomain: 'teamzo-push-app.firebaseapp.com',
  projectId: 'teamzo-push-app',
  storageBucket: 'teamzo-push-app.firebasestorage.app',
  messagingSenderId: '310581291802',
  appId: '1:310581291802:web:044480cd63043e84369aa3',
})

// Payloads carry a `notification` block, so the browser displays them itself;
// this just keeps the worker registered and handles click-through.
firebase.messaging()

self.addEventListener('notificationclick', (event) => {
  event.notification.close()
  // the push's data (action, lead_id …) says where to go — the app's /go page turns it into the right address
  const d = (event.notification.data && (event.notification.data.FCM_MSG ? event.notification.data.FCM_MSG.data : event.notification.data)) || {}
  const url = d.action ? '/go?' + new URLSearchParams(d).toString() : '/'
  event.waitUntil(clients.matchAll({ type: 'window', includeUncontrolled: true }).then((list) => {
    for (const c of list) { if ('focus' in c) { c.navigate(url).catch(() => {}); return c.focus() } }
    return clients.openWindow(url)
  }))
})

// ── PWA: offline screen only ─────────────────────────────────────────────────
const OFFLINE_CACHE = 'teamzo-offline-v1'
const OFFLINE_URL = '/offline.html'

self.addEventListener('install', (event) => {
  event.waitUntil(caches.open(OFFLINE_CACHE).then((c) => c.addAll([OFFLINE_URL, '/teamzo-icon.png'])))
})

self.addEventListener('activate', (event) => {
  event.waitUntil(caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== OFFLINE_CACHE).map((k) => caches.delete(k)))).then(() => self.clients.claim()))
})

// Page navigations only: network as normal, and if it fails (no connection) show the offline page. Everything else is untouched.
self.addEventListener('fetch', (event) => {
  if (event.request.mode !== 'navigate') return
  event.respondWith(fetch(event.request).catch(() => caches.match(OFFLINE_URL)))
})

// The app's "update available" banner asks the waiting worker to take over.
self.addEventListener('message', (event) => {
  if (event.data && event.data.type === 'SKIP_WAITING') self.skipWaiting()
})
