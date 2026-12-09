# Журнал изменений

Формат: записи по этапам плана (.docs/plan.md), новые сверху.

## 2026-12-09 — Этап 1: каркас — готов

- Скелет Laravel 12 (PHP 8.3), платформа зафиксирована 8.3 в composer.json.
- Docker-окружение: php-fpm 8.3-alpine (pdo_pgsql, redis, intl, zip, gd, bcmath, opcache), nginx, PostgreSQL 16, Redis 7; `docker compose up -d`, приложение на http://localhost:8080.
- `.env`: PostgreSQL, Redis, локаль ru, таймзона Europe/Moscow.
- Breeze (blade, тёмная тема) + Livewire 4; ассеты собираются node-контейнером (`docker run --rm -v "$PWD":/app -w /app node:22-alpine npm run build`).
- Мультиарендность: миграции tenants/memberships/users(+phone, telegram_chat_id), TenantContext, глобальный scope BelongsToTenant, создание/выбор/переключение мастерских, приглашения по подписанной ссылке.
- Layout: боковая панель на компьютере (lg+), нижнее меню на телефоне, русские подписи, тёмная тема.
- Тесты: 39 passed (112 assertions) — Breeze auth + tenancy (контекст, scope, управление мастерскими, приглашения signed/unsigned).
- Layout: боковая панель на компьютере (lg+), нижнее меню на телефоне, русские подписи, тёмная тема.
