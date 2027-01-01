# Data handling

The integration runs on the operator's Nextcloud instance. It sends mailbox checks, creation and access updates to the mailcow host configured by the administrator. The app has no analytics, telemetry or external backend of its own.

Nextcloud stores the chosen mailcow address and domain, the API key in encrypted application configuration, and the identifiers and state of managed mailbox bindings. Mailcow receives the API key over verified HTTPS and the address and mailbox settings needed for each operation. For a new mailbox, the app generates a random initial password for mailcow.

When optional OIDC is enabled, mailcow requests the identity of the linked mailbox from Nextcloud. The response is limited to the currently enabled user and an active mailbox bound to that user, and requires a valid access token for the configured mailcow client. Nextcloud passwords, security key registrations and second-factor secrets stay with Nextcloud. Mail content remains on the mail server and is not accessed by this integration.

Nextcloud stores the last observed usage and quota in bytes, the check time and the status of each binding. Search runs locally. Search terms appear in the page URL and may be retained in browser history or server access logs.

For enabled personal controls, the server reads mailcow app password metadata for the mailbox and aliases for its domain. It filters these responses on the server. Other users’ addresses, private comments and password hashes are not passed to the browser. Device names and alias suffixes are sent to mailcow with a binding marker. A new random app password is sent to mailcow and returned once to its owner in a non-cacheable response. The integration does not save it in Nextcloud. Copying it puts it on the device clipboard.

The app stores binding state to retry failed requests and prevent a reused Nextcloud account ID from claiming an earlier mailbox. Disabling or deleting a Nextcloud account disables the mailbox without deleting mail. The operator manages mail retention and removal in mailcow. Remove or revoke the integration's API key in mailcow when decommissioning it.

The local operation log retains timestamps, the binding identifier, the desired state, outcome and retry information for 30 days. Nextcloud administrator notifications identify the affected mailbox when a disable operation repeatedly fails. The connection diagnostics download contains test results, without addresses, passwords, API keys or API response bodies.

# Обработка данных

Nextcloud сохраняет последние полученные значения занятого места и квоты в байтах, время проверки и состояние привязки. Поиск выполняется локально. Поисковый запрос входит в адрес страницы и может сохраниться в истории браузера и журналах веб-сервера.

Если включены личные настройки, сервер запрашивает у mailcow сведения о паролях своего ящика и псевдонимах его домена. На сервере ответы фильтруются. Чужие адреса, служебные комментарии и хеши паролей не передаются в браузер. Названия устройств и окончания псевдонимов передаются в mailcow с меткой привязки. Новый случайный пароль отправляется в mailcow и один раз возвращается владельцу в ответе с запретом кеширования. Интеграция не сохраняет его в Nextcloud. При копировании пароль остаётся в буфере обмена устройства.

Интеграция работает на сервере Nextcloud администратора. Она обращается к настроенному mailcow для проверки, создания и изменения доступности ящиков. В приложении нет аналитики, телеметрии или собственного внешнего сервера.

Nextcloud хранит адрес сервера и домен mailcow, ключ API в зашифрованной конфигурации и состояние привязок. Mailcow получает ключ API по HTTPS с проверкой сертификата и параметры, необходимые для конкретной операции. При создании ящика приложение задаёт случайный начальный пароль в mailcow.

При входе через OIDC mailcow запрашивает у Nextcloud идентификатор связанного ящика. Ответ выдаётся только для действующего токена настроенного клиента, включённого пользователя и его активного ящика. Пароли Nextcloud, данные регистрации ключей безопасности и секреты второго фактора остаются в Nextcloud. Интеграция не читает письма.

Состояние привязки хранится для повтора операций после сбоя и защиты старых ящиков при повторном использовании логина. При отключении или удалении пользователя доступ к ящику отключается, письма сохраняются. Срок хранения и удаление писем задаёт администратор mailcow. При выводе интеграции из эксплуатации отзовите её ключ API в mailcow.

Локальный журнал операций хранит время, идентификатор привязки, ожидаемое состояние, результат и сведения о повторе за 30 дней. Уведомление администратору Nextcloud о повторяющейся ошибке отключения содержит адрес затронутого ящика. В файл диагностики входят результаты проверки подключения. Адреса, пароли, ключи и тела ответов API в выгрузку не входят.
