# PR #14: отдельная локальная проверка

Запускать из `~/avtoporogi_new_shop/dvashop-related`. Основной `docker-compose.yml` не используется. Не переключать основную ветку и не запускать команды в `dvashop`.

```bash
cd ~/avtoporogi_new_shop/dvashop-related
docker compose -p dvashop-pr14-review -f docker/related-review/compose.yml up -d browser
docker compose -p dvashop-pr14-review -f docker/related-review/compose.yml logs preview
```

Нужны уже имеющийся образ `dvashop-php:local`, зависимости `vendor/` и собранные ресурсы `public/build/manifest.json` внутри этого worktree. При отсутствии ресурсов запускать сборку только здесь, не в основной папке.

В логах `preview` выводятся точные ссылки с фактическими ID созданных поколений. В подготовленном окружении:

- Alfa Romeo 156: <http://127.0.0.1:8094/products/pr14-front-arch?generation=1> — передняя внутренняя и задняя арка Alfa, без Acura.
- Acura Integra: <http://127.0.0.1:8094/products/pr14-front-arch?generation=2> — соответствующие две детали Acura, без Alfa.
- Нет подтверждённой совместимости: <http://127.0.0.1:8094/products/pr14-empty-arch> — нет ни заголовка, ни контейнера рекомендаций.
- Задняя арка: <http://127.0.0.1:8094/products/pr14-rear-arch> — внутренняя задняя, передняя арка и действительный тип `baraban`.

Это демонстрационные фабричные товары, а не копия рабочего каталога. Исходная передняя арка намеренно имеет две применяемости, причём Acura — первичная. Смена `generation` должна менять именно рекомендации. Остальное представление первичной применяемости страницы в этом исправлении не меняется.

Если Docker работает на удалённом сервере, пробросить порт `8094` через SSH (`ssh -L 8094:127.0.0.1:8094 USER@HOST`) и открыть эти адреса на своём компьютере. Обычный магазин на старом порту продолжит обслуживать старую ветку.

## Изоляция

- Собственный Compose-проект `dvashop-pr14-review`; ни один сервис основного проекта не перезапускается.
- Код и ресурсы смонтированы из этого worktree только для чтения. Запись разрешена только в tmpfs для storage, bootstrap/cache и тестового кэша.
- MySQL 8.4 хранит данные в tmpfs `/var/lib/mysql`. Docker data volumes не подключаются. Порт БД не публикуется.
- MySQL и PHP подключены только к внутренней сети этого проекта. Отдельный nginx публикует лишь HTTP на `127.0.0.1:8094`.
- `dvashop_related_preview` содержит только демонстрационные фикстуры. Тесты используют другую схему `dvashop_related_test` и откатывают транзакцию каждого сценария.
- Bootstrap проверяет `APP_ENV`, драйвер, hostname и точное имя схемы до подготовки данных. Выполняются только обычные миграции в одноразовых схемах. `migrate:fresh`, `db:seed` и сброс рабочих таблиц не используются.
- Почта, внешние интеграции, поиск через Meilisearch и мониторинг отключены. Очереди и планировщик не запускаются.

## Профильные тесты на MySQL

```bash
docker compose -p dvashop-pr14-review -f docker/related-review/compose.yml run --rm tests
```

`phpunit.related-mysql.xml` ограничен `RelatedProductsTest.php`; защитный helper допускает только hostname `dvashop_related_mysql` и схему `dvashop_related_test`. Конфигурация не предназначена для основного Compose-проекта.

Тот же профиль на SQLite в памяти:

```bash
docker run --rm --network none \
  -v "$PWD:/var/www/html" -w /var/www/html --entrypoint php \
  dvashop-php:local vendor/bin/pest tests/Feature/Storefront/RelatedProductsTest.php --compact
```

Остановить только это окружение:

```bash
docker compose -p dvashop-pr14-review -f docker/related-review/compose.yml down
```

Данные tmpfs исчезнут. Повторный запуск создаст только демонстрационные данные заново, не затрагивая рабочие контейнеры, схемы и volumes.
