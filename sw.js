// Сервис-воркер: Стратегия Network-First для интерфейса (работает оффлайн). API-запросы идут только через сеть.
const C = 'lists-v10'; // Увеличили версию для обновления кэша у пользователей

// Файлы оболочки приложения (App Shell), которые критически важны для работы оффлайн
const ASSETS = [
  '/index.php',
  '/manifest.json',
  '/icon.svg',
  '/icon-192.png',
  '/icon-512.png'
  // TODO: Если у вас есть отдельные файлы стилей или скриптов (например, '/css/style.css', '/js/app.js'), 
  // обязательно добавьте их пути сюда через запятую, чтобы они тоже работали без интернета.
];

self.addEventListener('install', e => {
  e.waitUntil(
    caches.open(C)
      .then(c => c.addAll(ASSETS))
      .catch((err) => console.error('Ошибка предкэширования:', err))
  );
  self.skipWaiting();
});

self.addEventListener('activate', e => {
  e.waitUntil(
    caches.keys()
      .then(k => Promise.all(k.filter(x => x !== C).map(x => caches.delete(x))))
      .then(() => clients.claim())
  );
});

self.addEventListener('fetch', e => {
  const r = e.request;
  
  // Обрабатываем только GET-запросы
  if (r.method !== 'GET') return;
  
  const u = new URL(r.url);
  
  // Обрабатываем только запросы к нашему сайту
  if (u.origin !== location.origin) return;

  // КРИТИЧЕСКИ ВАЖНО: Полностью игнорируем API-запросы синхронизации данных.
  // Они не должны кэшироваться сервис-воркером, их контролирует ваш JS-скрипт.
  // Замените '/api/' на часть URL, которую используют ваши PHP-скрипты для сохранения списков (например, 'action=save' или 'api.php')
  if (u.pathname.includes('/api/') || u.search.includes('action=save')) {
    return;
  }

  // Стратегия Network-First (Сначала сеть) для интерфейса сайта
  e.respondWith(
    fetch(r)
      .then(res => {
        // Если ответ успешный, обновляем локальную копию в кэше
        if (res.status === 200) {
          const cp = res.clone();
          caches.open(C).then(c => c.put(r, cp));
        }
        return res;
      })
      .catch(() => {
        // Если интернета нет (fetch упал), отдаем файл из кэша
        return caches.match(r).then(cachedResponse => {
          if (cachedResponse) {
            return cachedResponse;
          }
          // Если в кэше нет точного совпадения (например, открыта страница index.php с параметрами),
          // возвращаем базовый корень приложения index.php, чтобы интерфейс запустился в оффлайне
          if (r.mode === 'navigate') {
            return caches.match('/index.php');
          }
        });
      })
  );
});
