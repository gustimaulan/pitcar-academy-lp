# Pitcar Academy Landing Page

Landing page conversion-oriented untuk Pitcar Academy. Funnel utama: CTA → short lead form → Laravel Lead API → WhatsApp Education Consultant.

## 📁 Struktur Proyek

```
pitcar-academy-lp/
├── public/                 # Static image and favicon assets
├── src/
│   ├── components/         # Reusable components
│   │   ├── Header.astro
│   │   ├── Footer.astro
│   │   ├── HeroSection.astro
│   │   ├── PackageCard.astro
│   │   ├── AdvantageSection.astro
│   │   ├── FaqSection.astro
│   │   ├── CtaSection.astro
│   │   ├── LeadForm.astro
│   │   ├── FunnelAnalytics.astro
│   │   ├── SeoHead.astro
│   │   └── WhatsAppButton.astro
│   ├── content.config.ts   # ← EDIT INI untuk update konten!
│   ├── lib/leads.ts        # Typed Lead API client dan WhatsApp fallback
│   ├── layouts/
│   │   └── BaseLayout.astro
│   ├── pages/
│   │   ├── index.astro     # Landing page utama
│   │   ├── faq.astro       # FAQ page
│   │   ├── robots.txt.ts   # Generated dari SITE_URL
│   │   ├── sitemap.xml.ts  # Generated dari SITE_URL
│   │   └── admin/          # RESERVED — LMS placeholder
│   │       └── index.astro
│   └── styles/
│       └── global.css
├── backend/                # Laravel Lead API + Filament dashboard — see backend/README.md
├── docs/                   # Lead API contract, release checklist, revamp proposal
├── astro.config.mjs
├── tailwind.config.js
├── Dockerfile
├── nginx.conf
└── package.json
```

## 🚀 Quick Start

### Development
```bash
npm install
cp .env.example .env
npm run dev        # http://localhost:4321
```

Node 18.20.8+ is required (Astro 5) — Node 16 stops the dev server outright.
Full local setup, including seeding the dashboard with sample leads, is in
[docs/local-development.md](docs/local-development.md).

The lead API lives in `backend/`:

```bash
cd backend && composer install && php artisan migrate && php artisan serve
```

Then set `PUBLIC_LEAD_API_BASE_URL=http://127.0.0.1:8000` in `.env` and restart
the dev server. Full variable reference and the common mistakes are in
[docs/environment-setup.md](docs/environment-setup.md).

The sales dashboard lives at `/admin` on the backend (Filament): lead list with
filters, assignment, consultation notes, status history and CSV export.

### Two delivery modes

The form adapts to whether a lead API is configured at build time:

| `PUBLIC_LEAD_API_BASE_URL` | Behaviour |
| --- | --- |
| set | Lead is stored first; WhatsApp opens only after a successful response, carrying the `lead_code`. On failure nothing auto-opens — the visitor gets retry, copy-summary and a WhatsApp fallback. |
| empty | WhatsApp-direct: the API call is skipped and WhatsApp opens with the full summary. No lead row is created. |

The second mode exists so the landing page can ship before the API is live
without showing visitors an error. Analytics tags every funnel event with
`delivery_mode` (`api` or `whatsapp_direct`) so the two are separable in GA4.

### Production Build
```bash
npm run build      # Output ke dist/
npm run preview    # Preview build locally
```

## ⚙️ Konfigurasi Konten

Edit `src/content.config.ts` untuk mengubah konten bisnis tanpa menyentuh komponen:

- **Nomor WhatsApp**: secret repo `WA_PHONE_NUMBER` (format `62XXXXXXXXXX`).
  Workflow deploy memetakannya ke `PUBLIC_EDUCATION_CONSULTANT_WHATSAPP`.
- **Webhook Cekat AI**: secret `WA_WEBHOOK_URL`. Sekarang dipanggil dari
  backend Laravel setelah lead tersimpan, bukan dari browser — lihat
  `docs/deployment-backend.md`.
- **Google Analytics**: `PUBLIC_GA_ID`, default ada di `src/layouts/BaseLayout.astro`.
- **Google Tag Manager**: `PUBLIC_GTM_ID`, default ada di `src/layouts/BaseLayout.astro`. GA4 tetap dimuat langsung; jangan konfigurasi properti GA4 yang sama di GTM.
- **Paket Belajar**: Edit array `packages[]`
- **Keunggulan**: Edit array `advantages[]`
- **FAQ**: Edit array `faqs[]`
- **SEO Meta Tags**: Di masing-masing halaman (`index.astro`, `faq.astro`)

Konfigurasi integrasi melalui environment variables:

```dotenv
SITE_URL=https://academy.pitcar.co.id
PUBLIC_LEAD_API_BASE_URL=https://api.example.com
PUBLIC_EDUCATION_CONSULTANT_WHATSAPP=6281234567890
PUBLIC_EDUCATION_CONSULTANT_WHATSAPP_DISPLAY=+62 812-3456-7890
PUBLIC_GA_ID=G-XXXXXXXXXX
PUBLIC_GTM_ID=GTM-XXXXXXX
```

Semua `PUBLIC_*` terlihat di browser. Jangan menyimpan API key, token, atau credential Laravel/CRM di repository ini.

## Lead funnel

1. CTA mengarah ke form `#konsultasi`; CTA paket otomatis memilih program.
2. Form menangkap data kontak, qualification fields, UTM, referrer, dan sumber CTA.
3. Frontend mengirim typed payload ke `POST /api/leads`.
4. Setelah sukses, frontend membuka `whatsapp_url` dari backend atau membuat fallback URL dari nomor consultant.
5. Bila API gagal, pengguna diberi peringatan jelas dan pending lead disimpan lokal untuk retry—bukan dibuang diam-diam.

Attribution first-touch disimpan selama sesi agar UTM dan source CTA tidak hilang ketika pengunjung berpindah antara homepage dan FAQ. Analytics funnel mengirim event berikut tanpa PII:

- `cta_click`
- `lead_form_view`
- `lead_form_start`
- `lead_form_step_1_complete`
- `lead_submit`
- `lead_submit_success`
- `lead_submit_failed`
- `whatsapp_open`

Event membawa `source_cta`, `program_interest`, dan UTM. Event sukses/WhatsApp juga membawa `lead_code` serta `qualification` bila sudah tersedia.

Kontrak lengkap Laravel: [`docs/lead-api-contract.md`](docs/lead-api-contract.md).

## SEO dan social preview

- `astro.config.mjs` adalah sumber origin situs.
- Canonical, `og:url`, `og:image`, dan Twitter Card dinormalisasi menggunakan `URL`, sehingga input relatif maupun absolut tidak akan di-join dua kali.
- `sitemap.xml` dibuat saat build dari `src/pages/sitemap.xml.ts`.
- `robots.txt` dibuat saat build dari `src/pages/robots.txt.ts` agar domain staging/production mengikuti `SITE_URL`.
- JSON-LD organisasi, program, penawaran, dan FAQ dirender di `<head>`.
- OG image tersedia di `public/og-image.webp` dengan ukuran 1200×630.

Checklist integrasi backend, staging, analytics, dan release tersedia di [`docs/release-checklist.md`](docs/release-checklist.md).

## 🐳 Deploy ke VPS (Docker)

```bash
# Build image
docker build -t pitcar-academy-lp .

# Run container
docker run -d \
  --name pitcar-academy \
  --restart unless-stopped \
  -p 80:80 \
  -v /etc/letsencrypt:/etc/letsencrypt:ro \
  pitcar-academy-lp
```

## 🔒 Nginx + Let's Encrypt

```bash
# Install certbot
sudo apt install certbot python3-certbot-nginx

# Get certificate
sudo certbot --nginx -d academy.pitcar.co.id

# Restart nginx
sudo systemctl restart nginx
```

## 🔧 Deploy via GitHub Actions

```yaml
# .github/workflows/deploy.yml
name: Deploy to VPS
on:
  push:
    branches: [main]

jobs:
  build-deploy:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      
      - name: Setup Node
        uses: actions/setup-node@v4
        with:
          node-version: 20
          
      - name: Install & Build
        run: |
          npm ci
          npm run build
          
      - name: Deploy to VPS
        uses: appleboy/scp-action@master
        with:
          host: ${{ secrets.VPS_HOST }}
          username: ${{ secrets.VPS_USER }}
          key: ${{ secrets.SSH_KEY }}
          source: "dist/*"
          target: "/var/www/pitcar-academy/"
          
      - name: Reload Nginx
        uses: appleboy/ssh-action@master
        with:
          host: ${{ secrets.VPS_HOST }}
          username: ${{ secrets.VPS_USER }}
          key: ${{ secrets.SSH_KEY }}
          script: sudo systemctl reload nginx
```

## 📱 Routes

| Route | Deskripsi |
|-------|-----------|
| `/` | Landing Page utama |
| `/faq` | Halaman FAQ lengkap |
| `/kelas-online` | Halaman jualan kelas online — `noindex` sampai siap |
| `/kelas` | Dashboard siswa (prototipe) |
| `/kelas/[slug]` | Pemutar pelajaran, 27 halaman |
| `/kelas/profil` | Profil dan statistik belajar |

Dashboard lead untuk tim sales **tidak ada di sini**. Ia bagian dari backend
Laravel — lihat tabel di bawah.

Panduan deploy backend: [docs/deployment-backend.md](docs/deployment-backend.md).

## 🔐 Dua panel yang berbeda

| Panel | Untuk siapa | URL |
|-------|-------------|-----|
| Dashboard lead | Sales & admin | `{host backend}/admin` — lokal `http://127.0.0.1:8000/admin` |
| Area belajar | Peserta kelas online | `{host frontend}/kelas` — lokal `http://localhost:4321/kelas` |

Keduanya kebetulan sama-sama memakai path `/admin` dan `/kelas`, tetapi berada
di **host yang berbeda**. Dashboard lead berjalan di aplikasi Laravel, bukan di
landing page Astro.

Rute panel lead: `/admin/leads`, `/admin/education-consultants`, `/admin/users`.

## 🔮 Roadmap LMS

Prototipe area belajar sudah ada di `/kelas` sebagai halaman statis Astro
dengan data contoh. Yang belum ada:

1. Autentikasi peserta — saat ini nama peserta di-hardcode
2. Penyimpanan progres — sekarang hanya bertahan di memori halaman
3. Hosting video — setiap slot pemutar masih kosong
4. Checkout — payment gateway masih di luar scope

Placeholder lama di `/admin` sudah dihapus: namanya menyesatkan untuk area
peserta, dan path itu bertabrakan dengan dashboard lead di backend.

---

Built with Astro + Tailwind CSS • Hosted on VPS
