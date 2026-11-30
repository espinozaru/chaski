# CHASKI · Help and glossary

Generated from `chaski-app/help.php` (the same text as the panel page /admin/ayuda).

[English](#english) · [Русский](#русский) · [Español](#español)

---

## English

### Before you start

CHASKI is not a one-click service. You need basic technical skills: upload files to a hosting with PHP and HTTPS, find your way around Meta's developer dashboard (about 30 screens the first time) and copy values between Meta and this panel. If that sounds new, paste the AI setup prompt into ChatGPT, Claude or Codex — it guides you one screen at a time — or ask someone technical for half an hour of help.

### How CHASKI works, in 5 steps

1. Someone comments a keyword under your post, for example «guide».
2. Meta instantly sends that comment to your server: this message is the webhook.
3. CHASKI checks Meta's signature, looks for an auto-reply for that post and that word (typos included).
4. Through the official API it sends one private message with your text and link, and a public reply under the comment.
5. The delivery goes to the Log: date, keyword, @username and result.

### Glossary

- **Webhook** — An automatic message Meta sends to your server the moment something happens (a comment, a DM). CHASKI listens at https://your-domain/webhook/.
- **Callback URL** — The address of your webhook, pasted in Meta so it knows where to send events.
- **Verify token** — A password-like word CHASKI generates; Meta sends it once to confirm the webhook is yours. It cannot be used to send messages.
- **Meta app** — Your free «app» on developers.facebook.com. It is not something you install: it is the official permission for your server to use the Instagram API.
- **App ID and App Secret** — The name and the password of your Meta app (App settings → Basic). The App Secret is secret: it only goes into this panel, never into a chat.
- **Access token** — A long key that lets CHASKI act on behalf of your Page. You paste a short-lived User token once; CHASKI turns it into a Page token that does not expire.
- **Graph API and Graph API Explorer** — Graph API is Meta's official way for programs to talk to Instagram. The Explorer is Meta's web tool where you generate the token by ticking permissions.
- **Permissions** — What your app is allowed to do: read comments (instagram_manage_comments), send messages (instagram_manage_messages), receive webhooks (pages_manage_metadata)…
- **Standard Access and testers** — Until Meta reviews your app, it only messages people with a role on it (App roles → testers). Good for trying CHASKI with your own second account.
- **Advanced Access (App Review)** — Meta's review that lets your app answer everyone. It asks for a short screencast and, often, business verification. You request it once.
- **Published (Live) app** — While the app is unpublished, Meta only sends test webhooks from its dashboard — not real comments. Publish it in Meta → Publish.
- **Facebook Page linked to Instagram** — Meta's API reaches a professional Instagram account through the Facebook Page it is linked to. Without that link CHASKI cannot connect.
- **Private reply and the 24-hour window** — A private reply is one DM answering a comment, within 7 days. Further messages are only allowed for 24 hours after the person writes to you.
- **Follow-gate** — Sending the link only to followers. Meta lets you check a follow only after the person messages you, so CHASKI asks them to follow and send the word by DM.
- **Hosting, subdomain and HTTPS** — Hosting is the rented server where CHASKI's files live; a subdomain (chaski.your-domain.com) gives it its own address; HTTPS (a free Let's Encrypt certificate) is required by Meta.
- **Signature (HMAC-SHA256)** — Every webhook comes signed with your App Secret. CHASKI rejects anything without a valid signature, so nobody can fake comments to your server.

---

## Русский

### Прежде чем начать

CHASKI — не сервис «в один клик». Нужны базовые технические навыки: загрузить файлы на хостинг с PHP и HTTPS, разобраться в панели разработчика Meta (в первый раз — около 30 экранов) и переносить значения между Meta и этой панелью. Если это звучит незнакомо, вставьте подсказку для ИИ в ChatGPT, Claude или Codex — она проведёт по одному экрану за раз — или попросите технического знакомого помочь полчаса.

### Как работает CHASKI — за 5 шагов

1. Человек пишет под вашим постом ключевое слово, например «гайд».
2. Meta сразу отправляет этот комментарий на ваш сервер — это сообщение и есть вебхук.
3. CHASKI проверяет подпись Meta и ищет автоответ для этого поста и этого слова (с опечатками тоже).
4. Через официальный API отправляет одно личное сообщение с вашим текстом и ссылкой и публичный ответ под комментарием.
5. Отправка попадает в журнал: дата, слово, @ник и результат.

### Глоссарий

- **Вебхук (webhook)** — Автоматическое сообщение, которое Meta отправляет на ваш сервер в момент события (комментарий, сообщение). CHASKI слушает адрес https://ваш-домен/webhook/.
- **Callback URL** — Адрес вашего вебхука; его вставляют в Meta, чтобы она знала, куда слать события.
- **Verify token** — Слово-пароль, которое создаёт CHASKI; Meta присылает его один раз, чтобы убедиться, что вебхук ваш. Отправлять сообщения с ним нельзя.
- **Приложение Meta** — Ваше бесплатное «приложение» на developers.facebook.com. Его не устанавливают: это официальное разрешение вашему серверу пользоваться API Instagram.
- **App ID и App Secret** — Имя и пароль вашего приложения Meta (App settings → Basic). App Secret — секрет: только в эту панель, никогда в чат.
- **Токен доступа** — Длинный ключ, с которым CHASKI действует от имени вашей страницы. Один раз вставляете короткий User token — CHASKI превращает его в бессрочный токен страницы.
- **Graph API и Graph API Explorer** — Graph API — официальный способ, которым программы общаются с Instagram. Explorer — веб-инструмент Meta, где вы создаёте токен, отмечая разрешения.
- **Разрешения (permissions)** — Что разрешено вашему приложению: читать комментарии (instagram_manage_comments), отправлять сообщения (instagram_manage_messages), получать вебхуки (pages_manage_metadata)…
- **Стандартный доступ и тестировщики** — Пока Meta не проверила приложение, оно пишет только людям с ролью в нём (App roles → тестировщики). Удобно, чтобы проверить CHASKI со своего второго аккаунта.
- **Расширенный доступ (App Review)** — Проверка Meta, после которой приложение отвечает всем. Нужно короткое видео с экрана и часто подтверждение бизнеса. Запрашивается один раз.
- **Опубликованное приложение (Live)** — Пока приложение не опубликовано, Meta присылает только тестовые вебхуки из панели, а не настоящие комментарии. Публикация: Meta → Publish.
- **Страница Facebook, связанная с Instagram** — API Meta добирается до профессионального аккаунта Instagram через связанную с ним страницу Facebook. Без этой связи CHASKI не подключится.
- **Приватный ответ и окно 24 часа** — Приватный ответ — одно личное сообщение в ответ на комментарий, в течение 7 дней. Следующие сообщения можно отправлять только 24 часа после того, как человек вам написал.
- **Follow-gate** — Ссылка только для подписчиков. Meta позволяет проверить подписку лишь после сообщения от человека, поэтому CHASKI просит подписаться и написать слово в директ.
- **Хостинг, поддомен и HTTPS** — Хостинг — арендованный сервер, где лежат файлы CHASKI; поддомен (chaski.ваш-домен.ru) даёт ему свой адрес; HTTPS (бесплатный сертификат Let's Encrypt) обязателен для Meta.
- **Подпись (HMAC-SHA256)** — Каждый вебхук подписан вашим App Secret. CHASKI отклоняет всё без верной подписи, поэтому никто не подделает комментарии к вашему серверу.

---

## Español

### Antes de empezar

CHASKI no es un servicio de un clic. Necesitas nociones técnicas básicas: subir archivos a un hosting con PHP y HTTPS, moverte por el panel de desarrolladores de Meta (unas 30 pantallas la primera vez) y copiar valores entre Meta y este panel. Si te suena nuevo, pega el prompt de configuración en ChatGPT, Claude o Codex —te guía pantalla a pantalla— o pide media hora de ayuda a alguien técnico.

### Cómo funciona CHASKI, en 5 pasos

1. Alguien comenta una palabra clave en tu post, por ejemplo «guía».
2. Meta envía al instante ese comentario a tu servidor: ese mensaje es el webhook.
3. CHASKI comprueba la firma de Meta y busca una autorespuesta para ese post y esa palabra (también con faltas).
4. Con la API oficial envía un mensaje privado con tu texto y tu enlace, y una respuesta pública bajo el comentario.
5. El envío queda en el Registro: fecha, palabra, @usuario y resultado.

### Glosario

- **Webhook** — Un mensaje automático que Meta envía a tu servidor en el momento en que pasa algo (un comentario, un mensaje). CHASKI escucha en https://tu-dominio/webhook/.
- **Callback URL** — La dirección de tu webhook; se pega en Meta para que sepa adónde enviar los avisos.
- **Verify token** — Una palabra tipo contraseña que genera CHASKI; Meta la envía una vez para confirmar que el webhook es tuyo. No sirve para enviar mensajes.
- **App de Meta** — Tu «app» gratuita en developers.facebook.com. No se instala: es el permiso oficial para que tu servidor use la API de Instagram.
- **App ID y App Secret** — El nombre y la contraseña de tu app de Meta (App settings → Basic). El App Secret es secreto: solo va en este panel, nunca en un chat.
- **Token de acceso** — Una clave larga con la que CHASKI actúa en nombre de tu página. Pegas una vez un User token de corta duración y CHASKI lo convierte en un token de página que no caduca.
- **Graph API y Graph API Explorer** — Graph API es la vía oficial de Meta para que los programas hablen con Instagram. El Explorer es la herramienta web de Meta donde generas el token marcando permisos.
- **Permisos** — Lo que tu app puede hacer: leer comentarios (instagram_manage_comments), enviar mensajes (instagram_manage_messages), recibir webhooks (pages_manage_metadata)…
- **Acceso estándar y testers** — Hasta que Meta revisa tu app, solo escribe a personas con un rol en ella (App roles → testers). Sirve para probar CHASKI con tu segunda cuenta.
- **Acceso avanzado (App Review)** — La revisión de Meta que permite a tu app responder a todo el mundo. Pide un vídeo corto de pantalla y, a menudo, verificar el negocio. Se pide una vez.
- **App publicada (Live)** — Mientras la app no está publicada, Meta solo envía webhooks de prueba desde su panel, no comentarios reales. Se publica en Meta → Publish.
- **Página de Facebook unida a Instagram** — La API de Meta llega a una cuenta profesional de Instagram a través de la página de Facebook a la que está unida. Sin esa unión CHASKI no se conecta.
- **Respuesta privada y ventana de 24 horas** — Una respuesta privada es un mensaje en respuesta a un comentario, dentro de 7 días. Los siguientes mensajes solo se permiten durante 24 horas después de que la persona te escriba.
- **Follow-gate** — Enviar el enlace solo a seguidores. Meta solo deja comprobar el seguimiento después de que la persona te escriba, así que CHASKI le pide seguirte y escribir la palabra por privado.
- **Hosting, subdominio y HTTPS** — El hosting es el servidor alquilado donde viven los archivos de CHASKI; un subdominio (chaski.tu-dominio.com) le da su propia dirección; Meta exige HTTPS (certificado gratuito de Let's Encrypt).
- **Firma (HMAC-SHA256)** — Cada webhook llega firmado con tu App Secret. CHASKI rechaza todo lo que no tenga una firma válida, así nadie puede falsificar comentarios hacia tu servidor.
