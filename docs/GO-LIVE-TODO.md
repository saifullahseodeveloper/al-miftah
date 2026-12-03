# Al-Miftah — Razorpay + Referral Tree: Baaki Kaam (Go-Live Checklist)

_Last updated: 3 Dec 2026_

Ye file batati hai ki kya ho chuka hai, aur live karne ke liye kya-kya baaki hai.
Claude ke saath naya chat shuru karo to bolo: **"al-miftah repo ki docs/GO-LIVE-TODO.md padho aur baaki kaam karo"**.

---

## ✅ Jo ho chuka hai

| Kaam | Kahan hai |
|---|---|
| Header ticker ka toota text ("ÃƒÂ¢…") theek | `main` (live) |
| Faltu / khatarnak files hatayi (scratch scripts, backups, SQLite, zip) | `main` (live) |
| Razorpay payment DB me save + member se link | branch `feature/razorpay-db-referral-paid-tree` |
| Profile header me "Paid ₹X / Not Paid" badge | same branch |
| Referral tree (sab levels) me har member ka Paid / Not paid + amount, filters, 30 sec auto-refresh | same branch |
| Admin tree + Donations me paid status | same branch |
| Webhook (browser band ho jaaye tab bhi payment record) + monthly kist record | same branch |
| Donor ko email receipt (info@al-miftah.org se) | same branch |
| Security: admin panel sirf admin ke liye, DB password code se bahar, XSS fix, double-approve fix | same branch |

⚠️ **Hostinger Auto Deployment ON hai** — `main` me jo jaata hai wo turant live hota hai.
Isliye payment branch merge karne se **pehle** config file banana zaroori hai, warna site 503 dikhayegi.

---

## ⏳ Baaki kaam (isi order me)

### 1. Razorpay Test setup
Razorpay Dashboard → **Test Mode ON**
- [ ] **API Keys**: Account & Settings → API Keys → Regenerate (without IP whitelist) → **Download Key Details** (Key Id `rzp_test_…` + Key Secret)
  - Note: 3 Dec 2026 ko nayi test key generate ki gayi — downloaded file sambhal ke rakho.
- [ ] **Webhook**: Account & Settings → Webhooks → Add New Webhook
  - URL: `https://al-miftah.org/razorpay-webhook.php`
  - Secret: khud banao (jaise `AlMiftah-Wh-2026-xxxxxx`) aur note karo
  - Alert email: `info@al-miftah.org`
  - Events: `payment.captured`, `payment.failed`, `order.paid`, `subscription.charged`
- [ ] **Monthly plan** (optional): +9 More → Subscriptions → Plans → Create Plan → Monthly, every 1 month, ₹30 → `plan_…` ID copy
  - Subscriptions menu na dikhe to skip karo — website par Monthly option apne aap chhup jaata hai.

### 2. WordPress ka faisla
- [ ] `al-miftah.org/wp-admin` koi use karta hai ya nahi? Nahi karta to use band karna (purana code, auto-update off).

### 3. Config file (merge se PEHLE)
- [ ] hPanel → File Manager → jis folder me `public_html` hai (aksar `domains/al-miftah.org/`), **usi me** (public_html ke andar nahi) file banao: `almiftah-config.php`
- [ ] Content = `admin-panel/config.sample.php` jaisa (payment branch me hai), values bharo:
  ```php
  <?php
  return [
      'db' => [
          'host' => '127.0.0.1',
          'name' => 'u425598304_Koe3K',
          'user' => 'u425598304_XS72t',
          'pass' => 'CURRENT_DB_PASSWORD',   // public_html/wp-config.php ki DB_PASSWORD line se
      ],
      'razorpay' => [
          'key_id'          => 'rzp_test_xxxx',
          'key_secret'      => 'xxxx',
          'webhook_secret'  => 'xxxx',
          'monthly_plan_id' => '',            // plan banaya ho to plan_xxxx
          'mock'            => false,
      ],
      'mail' => [
          'enabled'  => true,
          'from'     => 'info@al-miftah.org',
          'reply_to' => 'info@al-miftah.org',
      ],
      'admin_initial_password' => '',
  ];
  ```
  (Option 2: `public_html/admin-panel/config.local.php` naam se bhi chalega — git-ignored aur web se blocked.)

### 4. Payment branch live karna
- [ ] `feature/razorpay-db-referral-paid-tree` → `main` merge (auto-deploy ho jaayega)
- [ ] Check: homepage, donate, login → profile. "Site is temporarily unavailable" dikhe to config file ki jagah / DB password check karo.
- [ ] Pehli baar khulte hi DB me naye columns apne aap jud jaate hain (purana data safe).

### 5. DB password badalna (site chalne ke baad)
DB password purani GitHub history me public hai, isliye badalna zaroori hai.
- [ ] hPanel → Databases → user `u425598304_XS72t` → Change password
- [ ] **Turant** naya password daalo: `almiftah-config.php` **aur** `public_html/wp-config.php` (DB_PASSWORD)
- [ ] Site check karo

### 6. Live site par test payment (Test mode)
- [ ] Test member se login → Donate → ₹10
- [ ] Card `4111 1111 1111 1111`, koi bhi future expiry, CVV `123` — ya UPI `success@razorpay`
- [ ] Check: thank-you page · profile me "💚 Paid ₹10" · referrer ke tree me Paid · receipt email (spam bhi dekho) · Admin → Donations "Paid Online ✓" · Razorpay → Webhooks delivery status 200

### 7. Live mode
- [ ] Razorpay account activated / KYC complete
- [ ] Live mode me: API keys, webhook (same URL + events), plan — dobara banao
- [ ] Hostinger ka outgoing IP nikal ke **IP whitelist** lagao (live key ke liye)
- [ ] Live values **khud** config file me daalo — chat/GitHub me kabhi nahi
- [ ] ₹1 ka asli payment test (chaho to refund)

### 8. Security
- [ ] Admin panel (`/admin-panel`) ka password badlo
- [ ] GitHub repo **Private**: Settings → Danger Zone → Change visibility. Phir hPanel → Git → Deploy check; error aaye to deploy key GitHub → Settings → Deploy keys me add karo.

### 9. Purane monthly donors
- [ ] Razorpay → Subscriptions me purane button (`pl_…` subscription button) wale subscribers dekho
- [ ] Unhe message: login karke naye Monthly button se subscribe karein (taaki account + tree me dikhe)
- [ ] Naya subscribe hone ke baad purana subscription **cancel** (warna double katega)

### Baad me (optional)
- [ ] 80G receipt PDF (trust ka 80G number chahiye)
- [ ] Team me koi pay kare to referrer ko notification

---

## Technical notes (developer ke liye)
- Payment flow: `donate.php` → `payment-create.php` (order/subscription + `custom_donations` row status `created`) → Razorpay Checkout → `payment-verify.php` (HMAC + API check → `paid`) ; backup: `razorpay-webhook.php`
- Helpers: `admin-panel/payments_lib.php` · config loader: `admin-panel/config_loader.php`
- "Paid" = `custom_donations.status IN ('paid','approved')` (approved = admin ne manual proof approve kiya)
- `total_donated` ab hamesha SUM se recalc hota hai (`alm_recalc_user_total`)
- Tree JSON: `tree-data.php` (logged-in member ki downline)
- Local test: `admin-panel/config.local.php` me `'mock' => true` (sirf localhost par chalta hai) → `php -S localhost:8080`
