# CHASKI

**Tu propio autoresponder gratis para comentarios de Instagram.** Alguien comenta una palabra clave en tu post → en segundos recibe por mensaje privado tu texto y tu enlace, y su comentario recibe una respuesta pública («Te lo mandé por DM 👆»). En tu propio hosting: unas 1 200 líneas de PHP sencillo, sin servidor de base de datos y sin cuota mensual.

> **Antes de empezar:** CHASKI necesita nociones técnicas básicas: subir archivos a un hosting con PHP y HTTPS y moverse por el panel de desarrolladores de Meta. ¿Dudas? Lee la [ayuda y el glosario](GLOSSARY.md#español) (webhook, tokens, permisos… cada término en una frase) y usa el prompt para la IA.

[English](README.md) · [Русский](README.ru.md) · **¿Perdido? Pega [AI_SETUP_PROMPT.md](AI_SETUP_PROMPT.md) en ChatGPT, Claude o Codex y te guiará paso a paso.**

> Los *chaskis* eran los mensajeros incas que llevaban las noticias corriendo por los Andes.

## Qué hace

- Reglas por post (o para todos): varias palabras clave con sus faltas («guía, gia, guide…»); dan igual mayúsculas, signos y emojis.
- Un mensaje privado con tu texto y enlace, y una respuesta pública elegida al azar entre tus variantes.
- Modo «solo para seguidores»: pide seguirte y escribir la palabra por privado; entonces lo comprueba y manda el enlace.
- Panel en `/admin/` (English, Русский, Español): reglas, prueba de un comentario sin enviar nada, registro de envíos y estado de la conexión.
- Ignora tus propios comentarios, los duplicados y los demás posts. Solo guarda un registro de 90 días (fecha, regla, palabra, @usuario, resultado).

**No** sustituye a ManyChat: no tiene embudos, difusiones ni listas de contactos. Hace una cosa y la hace bien.

## Qué necesitas

1. Una **cuenta profesional de Instagram** (empresa o creador) **unida a una página de Facebook**.
2. Una **cuenta de Facebook** que administre esa página.
3. Cualquier **hosting con PHP y HTTPS**: PHP 8.1+ con `curl`, `pdo_sqlite` y `mbstring` (casi todos los tienen). Lo ideal es un subdominio como `chaski.tudominio.com`.
4. Una **política de privacidad** en tu web que mencione el autoresponder (Meta pide su dirección). Hay un párrafo de ejemplo al final.

## 1. Subir los archivos

```
chaski.tudominio.com/    ← carpeta pública del subdominio: aquí va el contenido de public/
chaski-app/              ← AL LADO (un nivel más arriba), NO dentro
```

En casi todos los hostings el subdominio se crea en el panel, ahí mismo se activa el certificado gratis de Let's Encrypt, y los archivos se suben con el administrador de archivos o por FTP. Abre `https://chaski.tudominio.com/`: tiene que decir **«CHASKI · Running.»**

Si tu hosting solo deja subir dentro de la carpeta pública, pon `chaski-app/` dentro: el `.htaccess` la bloquea en Apache y el panel te avisa. Para nginx, mira «nginx» en el README en inglés.

## 2. La app de Meta

[developers.facebook.com](https://developers.facebook.com) → My Apps → Create app:

1. Caso de uso: **«Manage messaging & content on Instagram»**. Cuando pregunte cómo, elige **«API setup with Facebook login»** (la vía «Unified login / Instagram login» exige una cartera de negocio y CHASKI no la usa).
2. Use cases → ese caso → **Customize → Permissions and features**: estos permisos tienen que estar en «Ready for testing»; pulsa **+ Add** donde haga falta:
   `instagram_basic`, `instagram_manage_comments` (no *instagram_business_manage_comments*), `instagram_manage_messages`, `pages_show_list`, `pages_read_engagement`.
3. **`pages_manage_metadata`** no está en esa lista: Dashboard → **Add use cases** → filtro «Content management» → **«Manage everything on your Page»** → Save → Customize → Permissions and features → `pages_manage_metadata` → **+ Add**.
4. **App settings → Basic**: copia el **App ID** y el **App Secret** (Show). Rellena **Privacy policy URL**, **User data deletion → Data deletion instructions URL** (tu política) y **Category** → Save changes.

## 3. Instalar CHASKI

Abre `https://chaski.tudominio.com/admin/?lang=es`. Pega el App ID y el App Secret y elige una contraseña para el panel (12 caracteres o más). CHASKI comprueba el secreto con Meta y te lleva a **Conexión**.

## 4. Webhook

Meta: Use cases → caso de Instagram → Customize → **Webhooks** → en la lista de productos elige **Instagram** (no «User») →

- **Callback URL** y **Verify token**: cópialos de la página Conexión de CHASKI → **Verify and save**.
- En «Webhook fields» activa **`comments`** y **`messages`** (un clic en cada uno, hasta que diga *Subscribed*).

En Conexión aparece ✓ *Verificado por Meta*. El botón **Test** junto a `comments` actualiza «Último aviso recibido».

## 5. Conectar tu Instagram

1. Abre el [Graph API Explorer](https://developers.facebook.com/tools/explorer/) → Meta App: tu app → User or Page: **User Token** → Add a Permission: los seis permisos (`instagram_basic`, `instagram_manage_comments`, `instagram_manage_messages`, `pages_show_list`, `pages_read_engagement`, `pages_manage_metadata`).
2. **Generate Access Token**. En la ventana de Facebook pulsa **«Edit settings»** (no «Continue»): «Opt in to current Pages only» → marca **solo tu página** → «current Instagram accounts only» → **solo tu Instagram** → Continue hasta el final.
3. Copia el token (aunque el botón diga todavía «Updating…») y pégalo en CHASKI → Conexión → **Conectar**. CHASKI lo convierte en un token de página que no caduca, suscribe tu página a la app y no lo vuelve a enseñar.

## 6. Ajuste de Instagram (en el teléfono)

Instagram → Configuración → **Mensajes y respuestas a historias → Controles de mensajes → Herramientas conectadas → Permitir acceso a los mensajes: activado.** Sin esto la API no puede mandar mensajes.

## 7. Publicar la app y probar

- Meta: menú izquierdo **Publish** → Publish. Mientras la app no esté publicada, Meta solo manda los avisos de prueba del panel, **no los comentarios reales, ni siquiera los tuyos**.
- Crea una regla en `/admin/` (enlace del post, palabras, mensaje, enlace, respuestas públicas) y pruébala en «Probar un comentario».
- Comenta la palabra **desde otra cuenta** (CHASKI ignora a propósito tus propios comentarios).

**Importante — a quién le llegan los mensajes:** una app publicada sin la revisión de Meta (App Review) tiene *Standard Access* y solo escribe a personas con rol en la app (App roles → testers). Para responder a **todo el mundo**, pide **Advanced Access** para esos permisos en App Review (Meta pedirá verificar el negocio y un vídeo). Cada persona instala CHASKI con **su propia app para su propia cuenta**, así que no hace falta ser «Tech Provider».

## Si algo falla

| Ves | Solución |
|---|---|
| «No Facebook Page with a linked Instagram…» | Genera el token otra vez con **Edit settings** y marca tu página y tu Instagram. Comprueba que la cuenta es profesional y está unida a esa página. |
| `Requires pages_manage_metadata permission` | Paso 2.3 y un token nuevo con ese permiso. |
| «Verify and save» falla | `https://…/webhook/` tiene que abrir por HTTPS; el verify token, copiado exacto. |
| Al comentar no pasa nada | App sin publicar (paso 7) · comentas desde tu propia cuenta · el campo comments no está suscrito · cuenta privada (Meta no avisa de comentarios en cuentas privadas). |
| Error en la respuesta privada `(#10)` / `(#200)` | Quien comenta no tiene rol en la app (Standard Access) o «Acceso a los mensajes» está apagado. |
| Error que menciona `pages_messaging` | Añade `pages_messaging` (caso de uso de Messenger) y genera un token nuevo. |

Registro y errores: `/admin/` → Últimos envíos.

## Párrafo de ejemplo para la política de privacidad

> **Respuestas automáticas en Instagram.** Si comentas una palabra clave en una publicación de @tucuenta, nuestra herramienta CHASKI te envía automáticamente un mensaje privado con el material o el enlace y responde a tu comentario en público. A través de la API oficial de Instagram tratamos tu identificador de Instagram, tu usuario, el texto de tu comentario o mensaje y, solo después de que nos escribas, si sigues la cuenta. Guardamos un registro de envíos (fecha, palabra, usuario, resultado) durante 90 días. No usamos estos datos para publicidad ni los cedemos a terceros. Para borrar tus datos, escribe a tu@tudominio.com.

## Alternativas

CHASKI hace una cosa: palabra en un comentario → un mensaje directo con enlace, en un hosting PHP normal. Si necesitas más (embudos, varios canales, chat con IA), mira otros proyectos abiertos:

- [ZernFlow](https://openalternative.co/alternatives/manychat) — automatización para Instagram, Facebook, WhatsApp, Telegram y más (MIT).
- [Botpress](https://github.com/botpress/botpress) — plataforma de chatbots con IA.
- [Typebot](https://github.com/baptisteArno/typebot.io) — constructor visual de conversaciones.

Más: [OpenAlternative](https://openalternative.co/alternatives/manychat) · [AlternativeTo](https://alternativeto.net/software/manychat/).

## Autor

**Denis Espinoza** — diseñador de marca peruano. Estudio [espinoza.ru](https://espinoza.ru): identidad, branding y sitios web. Herramientas gratis para diseñadores y negocios — [kit.espinoza.ru](https://kit.espinoza.ru). Telegram — [@espinozadesign](https://telegram.me/espinozadesign) · Instagram — [@wwwespinozaru](https://instagram.com/wwwespinozaru).

## Licencia

CHASKI es un proyecto independiente y no está afiliado, respaldado ni patrocinado por ManyChat, Inc. ni Meta Platforms, Inc. ManyChat, Instagram y Meta son marcas de sus respectivos dueños y se mencionan solo para describir con qué funciona CHASKI y en qué se diferencia.

MIT © 2026 Denis Espinoza — [espinoza.ru](https://espinoza.ru). Úsalo, cámbialo y compártelo. Sin garantía: tú respondes de cumplir las condiciones de Meta y las leyes de tu país.
