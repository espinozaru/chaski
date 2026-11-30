# CHASKI

**Your own free Instagram comment-to-DM autoresponder.** Someone comments a keyword on your post → they get your text and link in a private message within seconds, and their comment gets a public reply ("Sent you a DM 👆"). Self-hosted, about 1 200 lines of plain PHP, no database server, no monthly fee.

> **Before you start:** CHASKI needs basic technical skills — uploading files to a PHP hosting with HTTPS and finding your way around Meta's developer dashboard. Not sure? Read the [help and glossary](GLOSSARY.md) (webhook, tokens, permissions… explained in one line each) and use the AI setup prompt.

[Русский](README.ru.md) · [Español](README.es.md) · **Lost? Paste [AI_SETUP_PROMPT.md](AI_SETUP_PROMPT.md) into ChatGPT, Claude or Codex and it will guide you step by step.**

> *Chaski* were the Inca relay messengers who ran messages across the Andes.

## What it does

- Keyword rules per post (or for all posts): several keywords with typos («guide, gaid, гайд…»), case, punctuation and emojis ignored.
- One private reply with your text + link, and a public reply picked at random from your variants.
- Optional "followers only" rules: asks people to follow and send the keyword by DM, then checks and sends the link.
- Panel at `/admin/` (English, Русский, Español): rules, a "test a comment" box that sends nothing, delivery log, connection status.
- Ignores your own comments, duplicates and other posts. Keeps only a 90-day log (date, rule, keyword, @username, result).

It is **not** a ManyChat replacement: no funnels, broadcasts or contact lists. It does one job well.

## What you need

1. An **Instagram professional account** (Business or Creator) **linked to a Facebook Page**.
2. A **Facebook account** that manages that Page.
3. Any **PHP hosting with HTTPS**: PHP 8.1+ with `curl`, `pdo_sqlite`, `mbstring` (almost every hosting has them). A subdomain such as `chaski.yourdomain.com` is ideal.
4. A **privacy policy page** on your website that mentions the autoresponder (Meta asks for its URL). A sample paragraph is at the end of this file.

## 1. Upload

```
chaski.yourdomain.com/      ← the subdomain's public folder: put the contents of public/ here
chaski-app/                 ← NEXT TO it (one level up), NOT inside it
```

Most hostings let you create the subdomain in the control panel, issue a free Let's Encrypt certificate, and upload files with the file manager or FTP. Open `https://chaski.yourdomain.com/` — it must say **"CHASKI · Running."**

If your hosting only lets you upload inside the public folder, put `chaski-app/` inside it: the `.htaccess` blocks it on Apache, and the panel warns you. On nginx see "nginx" below.

## 2. Create the Meta app

At [developers.facebook.com](https://developers.facebook.com) → My Apps → Create app:

1. Use case: **"Manage messaging & content on Instagram"**. When asked how, choose **"API setup with Facebook login"** (the "Unified login / Instagram login" path needs a business portfolio and is not what CHASKI uses).
2. Use cases → that use case → **Customize → Permissions and features**: make sure these show "Ready for testing", clicking **+ Add** where needed:
   `instagram_basic`, `instagram_manage_comments` (not *instagram_business_manage_comments*), `instagram_manage_messages`, `pages_show_list`, `pages_read_engagement`.
3. **`pages_manage_metadata`** is not in that list: Dashboard → **Add use cases** → filter "Content management" → **"Manage everything on your Page"** → Save → Customize → Permissions and features → `pages_manage_metadata` → **+ Add**.
4. **App settings → Basic**: copy the **App ID** and the **App Secret** (Show). Fill **Privacy policy URL**, **User data deletion → Data deletion instructions URL** (your privacy page) and **Category** → Save changes.

## 3. Install CHASKI

Open `https://chaski.yourdomain.com/admin/`. Paste the App ID and App Secret and choose a panel password (12+ characters). CHASKI checks the secret with Meta and takes you to **Connection**.

## 4. Webhook

Meta: Use cases → Instagram use case → Customize → **Webhooks** → in the product list choose **Instagram** (not "User") →

- **Callback URL** and **Verify token**: copy both from CHASKI's Connection page → **Verify and save**.
- In "Webhook fields", switch on **`comments`** and **`messages`** (one click each, until they say *Subscribed*).

The Connection page now shows ✓ *Verified by Meta*. The **Test** button next to `comments` should update "Last event received".

## 5. Connect your Instagram

1. Open [Graph API Explorer](https://developers.facebook.com/tools/explorer/) → Meta App: your app → User or Page: **User Token** → Add a Permission: the six permissions above (`instagram_basic`, `instagram_manage_comments`, `instagram_manage_messages`, `pages_show_list`, `pages_read_engagement`, `pages_manage_metadata`).
2. **Generate Access Token**. In the Facebook window press **"Edit settings"** (not "Continue"): choose "Opt in to current Pages only" → tick **only your Page** → "current Instagram accounts only" → tick **only your Instagram** → Continue until it closes.
3. Copy the token (it may still say "Updating…", that's fine) and paste it in CHASKI → Connection → **Connect**. CHASKI turns it into a Page token that never expires, subscribes your Page to the app and never shows the token again.

## 6. Instagram setting (phone)

Instagram → Settings → **Messages and story replies → Message controls → Connected tools → Allow access to messages: ON.** Without it the API cannot send DMs.

## 7. Publish the app and test

- Meta: left menu **Publish** → Publish. While the app is unpublished Meta only sends the dashboard's test events, **not real comments — not even yours**.
- Create a rule in `/admin/` (post link, keywords, message, link, public replies) and try it in "Test a comment".
- Comment the keyword **from another account** (CHASKI ignores your own comments on purpose).

**Important — who gets messages:** a published app without Meta's App Review has *Standard Access*: it only messages people who have a role on the app (App roles → add them as testers). To answer **everyone**, request **Advanced Access** for the permissions above in App Review (Meta asks for business verification and a screencast). Each person installs CHASKI with **their own app for their own account**, so no "Tech Provider" status is needed.

## Troubleshooting

| You see | Fix |
|---|---|
| Token "No Facebook Page with a linked Instagram…" | Generate again and use **Edit settings** to tick your Page and Instagram. Check that the Instagram account is professional and linked to that Page. |
| `Requires pages_manage_metadata permission` | Step 2.3, then generate a new token with it. |
| Webhook "Verify and save" fails | `https://…/webhook/` must open over HTTPS; the verify token must be copied exactly. |
| Nothing arrives when you comment | App not published (step 7) · commenting from your own account · comments field not subscribed · account private (Meta sends no comment events for private accounts). |
| Private reply error `(#10)` / `(#200)` | The commenter has no role on the app (Standard Access) or "Allow access to messages" is off. |
| Error mentioning `pages_messaging` | Add `pages_messaging` (Messenger use case) and generate a new token. |

Delivery log and errors: `/admin/` → Latest deliveries.

## Files

```
public/index.php, .htaccess       the only public entry point (/webhook/, /admin/, /robots.txt)
chaski-app/chaski.php             webhook, rules, Meta API calls, log
chaski-app/admin.php, i18n.php    the panel and its translations
chaski-app/datos/                 created on install: secrets, rules, log (never commit it)
```

### Options (`chaski-app/datos/secretos.php`)

- `'home_url' => 'https://your-site.com/chaski/'` — the root of the subdomain redirects there (otherwise it shows "Running.").
- `'panel_lang' => 'ru'` — default language of the panel (`en`, `ru`, `es`); each visitor can switch it.
- `'alert_email' => 'you@your-domain.com'` — an email when the login is closed for everyone after many failed passwords (attack from many IPs). Each new lock lasts twice as long (15 min → … → 24 h); IPs you logged in from are never locked out.
- `'ip_header' => 'HTTP_X_REAL_IP'` — only if your hosting puts the visitor's IP in a proxy header; by default CHASKI uses REMOTE_ADDR, which cannot be faked.

### nginx

```nginx
location / { try_files $uri /index.php$is_args$args; }
location ~ ^/(chaski-app|\.) { deny all; }
location = /index.php { include fastcgi_params; fastcgi_param SCRIPT_FILENAME $document_root/index.php; fastcgi_pass unix:/run/php/php-fpm.sock; }
location ~ \.php$ { deny all; }
```

## Sample privacy paragraph

> **Instagram auto-replies.** When you comment a keyword on a post by @youraccount, our tool CHASKI automatically sends you one private message with the material or link and replies to your comment publicly. Through the official Instagram API we process your Instagram-scoped ID, username, the text of your comment or message and, only after you message us, whether you follow the account. We keep a delivery log (date, keyword, username, result) for 90 days. This data is not used for advertising or profiling and is not shared with third parties. To delete your data, email you@yourdomain.com.

In Russia, mention that Meta is recognised there as an extremist organisation when you name Instagram in public texts.

## Alternatives

CHASKI does one job: comment keyword → one DM with a link, on plain PHP hosting. If you need more (funnels, several channels, AI chat), look at other open-source projects:

- [ZernFlow](https://openalternative.co/alternatives/manychat) — automation for Instagram, Facebook, WhatsApp, Telegram and more (MIT).
- [Botpress](https://github.com/botpress/botpress) — a general chatbot platform with AI.
- [Typebot](https://github.com/baptisteArno/typebot.io) — a visual conversation builder.

More: [OpenAlternative](https://openalternative.co/alternatives/manychat) · [AlternativeTo](https://alternativeto.net/software/manychat/).

## Author

**Denis Espinoza** — brand designer from Peru. Studio [espinoza.ru](https://espinoza.ru): brand identity, branding and websites. Free tools for designers and businesses — [kit.espinoza.ru](https://kit.espinoza.ru). Telegram — [@espinozadesign](https://telegram.me/espinozadesign) · Instagram — [@wwwespinozaru](https://instagram.com/wwwespinozaru).

## Licence

CHASKI is an independent project and is not affiliated with, endorsed by or sponsored by ManyChat, Inc. or Meta Platforms, Inc. ManyChat, Instagram and Meta are trademarks of their respective owners and are mentioned only to describe what CHASKI works with or how it compares.

MIT © 2026 Denis Espinoza — [espinoza.ru](https://espinoza.ru). Use it, change it, share it. No warranty: you are responsible for following Meta's Platform Terms and your local laws.
