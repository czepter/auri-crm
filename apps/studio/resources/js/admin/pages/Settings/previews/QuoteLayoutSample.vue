<script setup lang="ts">
/**
 * Referenzmarkup fuer App\Quotes\Enums\QuoteLayout — eins zu eins die fuenf
 * Entwuerfe aus dem Design-Canvas (docs/superpowers/specs/
 * 2026-09-13-angebot-druck-layouts-design.md, §3), mit denselben
 * Beispieldaten. Kein Bildschirm der App: RenderQuotePdf baut dieselbe
 * Struktur serverseitig aus PHP, dieses Bauteil ist die versionierte
 * Referenz dafuer, nicht die Quelle.
 */
defineProps<{
  layout: 'classic' | 'minimal' | 'letter' | 'header_band' | 'structured' | 'letterhead'
}>()
</script>

<template>
  <div class="quote-layout-sample">
    <!-- Klassisch -->
    <div v-if="layout === 'classic'" class="k-a4">
      <div style="display:flex; justify-content:space-between; align-items:flex-start;">
        <div>
          <div class="k-wordmark">Atelier Nordlicht</div>
          <div class="k-wordmark-sub">Christian Zepter — Fotografie</div>

          <div class="k-recipient">
            <div class="from">Atelier Nordlicht, Christian Zepter · Bei den Mühren 7 · 20457 Hamburg</div>
            <div class="name">Muster GmbH</div>
            <div>Musterstraße 1</div>
            <div>12345 Musterstadt</div>
          </div>
        </div>

        <table class="k-meta">
          <tr><td colspan="2" style="padding-bottom:16px;"><span class="k-title" style="font-size:16px; margin:0;">Angebot</span></td></tr>
          <tr><td>Angebotsnr.</td><td>2026-014</td></tr>
          <tr><td>Datum</td><td>12.09.2026</td></tr>
          <tr class="valid"><td>Gültig bis</td><td>26.09.2026</td></tr>
        </table>
      </div>

      <table class="k-table" style="margin-top:48px;">
        <thead>
          <tr>
            <th>Beschreibung</th>
            <th class="num" style="width:64px;">Menge</th>
            <th class="num" style="width:96px;">Einzelpreis</th>
            <th class="num">Betrag</th>
          </tr>
        </thead>
        <tbody>
          <tr>
            <td>
              Fotoreportage
              <div class="k-item-desc">Begleitung von 2 Terminen, Bereitstellung in 2 Online-Galerien</div>
            </td>
            <td class="num">2</td>
            <td class="num">250,00&nbsp;€</td>
            <td class="num">500,00&nbsp;€</td>
          </tr>
          <tr>
            <td>
              Familienfoto-Ergänzung
              <div class="k-item-desc">Zusätzliches Gruppenfoto im Anschluss an den Termin</div>
            </td>
            <td class="num">1</td>
            <td class="num" colspan="2">inklusive</td>
          </tr>
        </tbody>
      </table>

      <table class="k-summary">
        <tr><td>Zwischensumme</td><td>500,00&nbsp;€</td></tr>
        <tr><td>Rabatt −10&nbsp;%</td><td>−50,00&nbsp;€</td></tr>
        <tr><td>Netto</td><td>450,00&nbsp;€</td></tr>
        <tr><td>USt. 19&nbsp;% von 450,00&nbsp;€</td><td>85,50&nbsp;€</td></tr>
        <tr class="total"><td>Gesamtbetrag</td><td>535,50&nbsp;€</td></tr>
      </table>

      <div class="k-footer">
        <strong>Atelier Nordlicht, Christian Zepter</strong> · Bei den Mühren 7 · 20457 Hamburg · hallo@atelier-nordlicht.de · atelier-nordlicht.de<br>
        Steuernummer 43/123/45678
      </div>
    </div>

    <!-- Minimal -->
    <div v-else-if="layout === 'minimal'" class="m-a4">
      <div class="m-content">
        <div class="m-word">Atelier Nordlicht</div>

        <div class="m-head">
          <span class="m-num">Angebot 2026-014</span>
          <span class="m-valid">Gültig bis 26.09.2026</span>
        </div>

        <div class="m-to">
          für <strong>Muster GmbH</strong> · Musterstraße 1, 12345 Musterstadt
        </div>

        <table class="m-table">
          <tr>
            <td>
              Fotoreportage <span class="m-desc" style="display:inline;">· 2 × 250,00&nbsp;€</span>
              <div class="m-desc">Begleitung von 2 Terminen, Bereitstellung in 2 Online-Galerien</div>
            </td>
            <td>500,00&nbsp;€</td>
          </tr>
          <tr class="m-included">
            <td>
              Familienfoto-Ergänzung
              <div class="m-desc">Zusätzliches Gruppenfoto im Anschluss an den Termin</div>
            </td>
            <td>inklusive</td>
          </tr>
          <tr class="m-total-row">
            <td>Zwischensumme</td>
            <td>500,00&nbsp;€</td>
          </tr>
          <tr>
            <td class="m-sub">Rabatt −10&nbsp;%</td>
            <td class="m-sub">−50,00&nbsp;€</td>
          </tr>
          <tr>
            <td class="m-sub">Netto</td>
            <td class="m-sub">450,00&nbsp;€</td>
          </tr>
          <tr>
            <td class="m-sub">USt. 19&nbsp;% von 450,00&nbsp;€</td>
            <td class="m-sub">85,50&nbsp;€</td>
          </tr>
          <tr>
            <td class="m-sub">Gesamtbetrag</td>
            <td class="m-sub m-net">535,50&nbsp;€</td>
          </tr>
        </table>

        <div class="m-note">Alle Preise verstehen sich zzgl. 19&nbsp;% Umsatzsteuer.</div>
      </div>

      <div class="m-footer">
        Atelier Nordlicht, Christian Zepter — Bei den Mühren 7, 20457 Hamburg — hallo@atelier-nordlicht.de — Steuernummer 43/123/45678
      </div>
    </div>

    <!-- Brief -->
    <div v-else-if="layout === 'letter'" class="e-a4">
      <div class="e-top">
        <span>Atelier Nordlicht, Christian Zepter · Bei den Mühren 7 · 20457 Hamburg</span>
        <span>Hamburg, 12.09.2026</span>
      </div>

      <div class="e-title">Angebot</div>
      <div class="e-sub">Nr. 2026-014 · gültig bis 26.09.2026</div>

      <div class="e-to">
        An<br><strong>Muster GmbH</strong><br>Musterstraße 1, 12345 Musterstadt
      </div>

      <div class="e-letter" style="margin-top:32px;">
        <p>vielen Dank für Ihre Anfrage. Ich freue mich, Ihnen folgendes Angebot zusammenzustellen.</p>
      </div>

      <table class="e-table">
        <thead>
          <tr><th>Beschreibung</th><th class="num" style="width:56px;">Menge</th><th class="num">Betrag</th></tr>
        </thead>
        <tbody>
          <tr>
            <td>
              Fotoreportage
              <div class="e-desc">Begleitung von 2 Terminen, Bereitstellung in 2 Online-Galerien à 250,00&nbsp;€</div>
            </td>
            <td class="num">2</td>
            <td class="num">500,00&nbsp;€</td>
          </tr>
          <tr>
            <td>
              Familienfoto-Ergänzung
              <div class="e-desc">Zusätzliches Gruppenfoto im Anschluss an den Termin</div>
            </td>
            <td class="num">1</td>
            <td class="num">inklusive</td>
          </tr>
        </tbody>
      </table>

      <table class="e-summary">
        <tr><td>Zwischensumme</td><td>500,00&nbsp;€</td></tr>
        <tr><td>Rabatt −10&nbsp;%</td><td>−50,00&nbsp;€</td></tr>
        <tr><td>Netto</td><td>450,00&nbsp;€</td></tr>
        <tr><td>USt. 19&nbsp;%</td><td>85,50&nbsp;€</td></tr>
        <tr class="e-total"><td>Gesamtbetrag</td><td>535,50&nbsp;€</td></tr>
      </table>

      <div class="e-close">
        <p>Das Angebot ist bis zum 26.09.2026 gültig. Für Rückfragen stehe ich jederzeit zur Verfügung.</p>
        <div class="sig">Christian</div>
      </div>

      <div class="e-footer">
        Atelier Nordlicht, Christian Zepter · hallo@atelier-nordlicht.de · atelier-nordlicht.de · Steuernummer 43/123/45678
      </div>
    </div>

    <!-- Kopfband -->
    <div v-else-if="layout === 'header_band'" class="h-a4">
      <div class="h-band">
        <div class="h-word">Atelier Nordlicht</div>
        <div>
          <div class="h-band-title">Angebot</div>
          <div class="h-band-num">Nr. 2026-014</div>
        </div>
      </div>

      <div class="h-body">
        <div class="h-meta-row">
          <span>Datum <strong>12.09.2026</strong></span>
          <span>Gültig bis <strong>26.09.2026</strong></span>
          <span>Kundennr. <strong>014</strong></span>
        </div>

        <div class="h-to">
          <div class="from">Atelier Nordlicht, Christian Zepter · Bei den Mühren 7 · 20457 Hamburg</div>
          <div class="name">Muster GmbH</div>
          <div>Musterstraße 1</div>
          <div>12345 Musterstadt</div>
        </div>

        <table class="h-table">
          <thead>
            <tr><th>Beschreibung</th><th class="num" style="width:64px;">Menge</th><th class="num" style="width:96px;">Einzelpreis</th><th class="num">Betrag</th></tr>
          </thead>
          <tbody>
            <tr>
              <td>
                Fotoreportage
                <div class="h-desc">Begleitung von 2 Terminen, Bereitstellung in 2 Online-Galerien</div>
              </td>
              <td class="num">2</td>
              <td class="num">250,00&nbsp;€</td>
              <td class="num">500,00&nbsp;€</td>
            </tr>
            <tr>
              <td>
                Familienfoto-Ergänzung
                <div class="h-desc">Zusätzliches Gruppenfoto im Anschluss an den Termin</div>
              </td>
              <td class="num">1</td>
              <td class="num" colspan="2">inklusive</td>
            </tr>
          </tbody>
        </table>

        <div class="h-summary">
          <table>
            <tr><td>Zwischensumme</td><td>500,00&nbsp;€</td></tr>
            <tr><td>Rabatt −10&nbsp;%</td><td>−50,00&nbsp;€</td></tr>
            <tr><td>Netto</td><td>450,00&nbsp;€</td></tr>
            <tr><td>USt. 19&nbsp;%</td><td>85,50&nbsp;€</td></tr>
            <tr class="h-total"><td>Gesamtbetrag</td><td>535,50&nbsp;€</td></tr>
          </table>
        </div>

        <div class="h-footer">
          Atelier Nordlicht, Christian Zepter · hallo@atelier-nordlicht.de · atelier-nordlicht.de · Steuernummer 43/123/45678
        </div>
      </div>
    </div>

    <!-- Struktur -->
    <div v-else-if="layout === 'structured'" class="b-a4">
      <div class="b-head">
        <div class="b-word">Atelier Nordlicht</div>
        <div>
          <div class="b-title">Angebot Nr. 2026-014</div>
        </div>
      </div>

      <div class="b-cards">
        <div class="b-card">
          <div class="b-label">Empfänger</div>
          <div style="font-weight:600;">Muster GmbH</div>
          <div>Musterstraße 1</div>
          <div>12345 Musterstadt</div>
        </div>
        <div class="b-card">
          <div class="b-label">Details</div>
          <div class="b-meta-grid">
            <span class="k">Datum</span><span class="v">12.09.2026</span>
            <span class="k">Gültig bis</span><span class="v">26.09.2026</span>
            <span class="k">Kundennr.</span><span class="v">014</span>
          </div>
        </div>
      </div>

      <div class="b-card" style="padding:0; overflow:hidden;">
        <table class="b-table">
          <thead>
            <tr>
              <th style="padding-top:16px;">Beschreibung</th>
              <th class="num" style="padding-top:16px; width:56px;">Menge</th>
              <th class="num" style="padding-top:16px; width:88px;">Einzelpreis</th>
              <th class="num" style="padding-top:16px;">Betrag</th>
            </tr>
          </thead>
          <tbody>
            <tr>
              <td>
                Fotoreportage
                <div class="b-desc">Begleitung von 2 Terminen, Bereitstellung in 2 Online-Galerien</div>
              </td>
              <td class="num">2</td>
              <td class="num">250,00&nbsp;€</td>
              <td class="num">500,00&nbsp;€</td>
            </tr>
            <tr>
              <td style="padding-bottom:16px;">
                Familienfoto-Ergänzung
                <div class="b-desc">Zusätzliches Gruppenfoto im Anschluss an den Termin</div>
              </td>
              <td class="num" style="padding-bottom:16px;">1</td>
              <td class="num" colspan="2" style="padding-bottom:16px;">inklusive</td>
            </tr>
          </tbody>
        </table>
      </div>

      <div class="b-summary-card">
        <table>
          <tr><td>Zwischensumme</td><td>500,00&nbsp;€</td></tr>
          <tr><td>Rabatt −10&nbsp;%</td><td>−50,00&nbsp;€</td></tr>
          <tr><td>Netto</td><td>450,00&nbsp;€</td></tr>
          <tr><td>USt. 19&nbsp;%</td><td>85,50&nbsp;€</td></tr>
          <tr class="b-total"><td>Gesamtbetrag</td><td>535,50&nbsp;€</td></tr>
        </table>
      </div>

      <div class="b-card b-footer-card">
        Atelier Nordlicht, Christian Zepter · Bei den Mühren 7 · 20457 Hamburg · hallo@atelier-nordlicht.de · atelier-nordlicht.de<br>
        Steuernummer 43/123/45678
      </div>
    </div>

    <!-- Briefkopf -->
    <div v-else-if="layout === 'letterhead'" class="l-a4">
      <div class="l-logo">Atelier Nordlicht</div>
      <div class="l-from">Atelier Nordlicht, Christian Zepter, Bei den Mühren 7 - 20457 Hamburg</div>

      <div class="l-head">
        <div class="l-to">
          <strong>Muster GmbH</strong><br>Musterstraße 1<br>12345 Musterstadt
        </div>
        <div class="l-info">
          <div class="l-title">ANGEBOT</div>
          <div class="l-meta"><span class="k">Angebotsnummer</span><span class="v">2026-014</span></div>
          <div class="l-meta"><span class="k">Angebotsdatum</span><span class="v">12.09.2026</span></div>
          <div class="l-meta"><span class="k">Gültig bis</span><span class="v">26.09.2026</span></div>
        </div>
      </div>

      <table class="l-table">
        <thead>
          <tr><th>#</th><th>Artikel</th><th class="num">Menge</th><th class="num">Preis</th><th class="num">Summe</th></tr>
        </thead>
        <tbody>
          <tr>
            <td>1</td>
            <td>
              Fotoreportage
              <div class="l-desc">Begleitung von 2 Terminen, Bereitstellung in 2 Online-Galerien</div>
            </td>
            <td class="num">2</td>
            <td class="num">250,00&nbsp;€</td>
            <td class="num">500,00&nbsp;€</td>
          </tr>
        </tbody>
      </table>

      <table class="l-summary">
        <tr><td>Zwischensumme</td><td>500,00&nbsp;€</td></tr>
        <tr><td>USt. 19&nbsp;%</td><td>95,00&nbsp;€</td></tr>
        <tr class="l-total"><td>Gesamtbetrag</td><td>595,00&nbsp;€</td></tr>
      </table>

      <div class="l-footer">
        <div><strong>Atelier Nordlicht, Christian Zepter</strong><br>Bei den Mühren 7<br>20457 Hamburg</div>
        <div><strong>E-Mail:</strong> hallo@atelier-nordlicht.de<br><strong>Webseite:</strong> atelier-nordlicht.de<br><strong>Steuernummer:</strong> 43/123/45678</div>
        <div><strong>Kontoinhaber:</strong> Christian Zepter<br><strong>IBAN:</strong> DE02 1203 0000 0020 2051<br><strong>BIC:</strong> BYLADEM1001</div>
      </div>
    </div>
  </div>
</template>

<style>
@import url('https://fonts.googleapis.com/css2?family=Hanken+Grotesk:wght@400;500;600;700&family=Fraunces:opsz,wght@9..144,500&display=swap');

/* Briefkopf */
.l-a4 {
  width: 794px; height: 1123px; background: #FFFFFF; color: #191919;
  font-family: 'Hanken Grotesk', 'Helvetica Neue', Arial, sans-serif;
  font-size:12px; line-height:16px; box-sizing: border-box;
  padding: 48px 48px 32px;
  display: flex; flex-direction: column;
}
.l-logo { align-self: flex-end; font-size: 24px; line-height: 32px; font-weight: 600; }
.l-from { margin-top: 48px; font-size: 12px; color: #6B6B6B; }
.l-head { display: flex; justify-content: space-between; margin-top: 8px; }
.l-info { width: 288px; }
.l-title { font-weight: 600; margin-bottom: 8px; }
.l-meta { display: flex; justify-content: space-between; padding: 4px 0; }
.l-meta .k { color: #6B6B6B; }
.l-table { width: 100%; border-collapse: collapse; margin-top: 48px; }
.l-table th { text-align: left; font-weight: 600; padding: 8px; border-bottom: 1px solid #E9E9E7; }
.l-table th.num, .l-table td.num { text-align: right; font-variant-numeric: tabular-nums; }
.l-table td { padding: 8px; vertical-align: top; }
.l-table tbody tr:last-child td { border-bottom: 1px solid #E9E9E7; }
.l-desc { margin-top: 4px; }
.l-summary { width: 288px; margin: 24px 0 0 auto; border-collapse: collapse; }
.l-summary td { padding: 4px 8px; }
.l-summary td:last-child { text-align: right; font-variant-numeric: tabular-nums; }
.l-summary .l-total td { border: 1px solid #E9E9E7; border-left: 0; border-right: 0; font-weight: 600; padding: 8px; }
.l-footer { margin-top: auto; display: flex; gap: 16px; }
.l-footer > div { flex: 1; }
</style>

<style scoped>
.quote-layout-sample { display: inline-block; border: 1px solid var(--rule); }

/* Klassisch */
.k-a4 {
  width: 794px; height: 1123px; background: #FFFFFF; color: #191919;
  font-family: 'Hanken Grotesk', 'Helvetica Neue', Arial, sans-serif;
  font-size:16px; line-height:24px; box-sizing: border-box;
  padding: 48px 48px 32px;
  display: flex; flex-direction: column;
}
.k-wordmark { font-size: 24px; font-weight: 600; }
.k-wordmark-sub { font-size: 12px; color: #6B6B6B; margin-top: 4px; }
.k-recipient { margin-top: 48px; font-size: 16px; }
.k-recipient .from { font-size: 12px; color: #6B6B6B; margin-bottom: 8px; }
.k-recipient .name { font-weight: 600; }
.k-meta { border-collapse: collapse; }
.k-meta td { padding: 4px 0; font-size: 12px; }
.k-meta td:first-child { color: #6B6B6B; padding-right: 24px; }
.k-meta td:last-child { text-align: right; font-variant-numeric: tabular-nums; }
.k-meta .valid td { font-weight: 600; }
.k-table { width: 100%; border-collapse: collapse; margin-top: 8px; }
.k-table th { text-align: left; font-size: 12px; font-weight: 600; color: #6B6B6B; text-transform: uppercase; padding: 0 0 8px; border-bottom: 1.5px solid #191919; }
.k-table th.num, .k-table td.num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
.k-table td { padding: 12px 0; border-bottom: 0.75px solid #E9E9E7; vertical-align: top; }
.k-item-desc { font-size: 12px; color: #6B6B6B; margin-top: 4px; }
.k-summary { width: 260px; margin-left: auto; margin-top: 4px; }
.k-summary td { padding: 4px 0; font-size: 12px; }
.k-summary td:last-child { text-align: right; font-variant-numeric: tabular-nums; }
.k-summary .total td { border-top: 1.5px solid #191919; padding-top: 8px; font-weight: 600; font-size: 16px; }
.k-footer { margin-top: auto; padding-top: 16px; border-top: 0.75px solid #E9E9E7; font-size: 12px; color: #6B6B6B; text-align: center; }
.k-footer strong { color: #191919; font-weight: 600; }

/* Minimal */
.m-a4 {
  width: 794px; height: 1123px; background: #FFFFFF; color: #191919;
  font-family: 'Hanken Grotesk', 'Helvetica Neue', Arial, sans-serif;
  font-size:16px; line-height:24px; box-sizing: border-box;
  padding: 48px 48px 48px;
  display: flex; flex-direction: column;
}
.m-content { max-width: 620px; margin: 0 auto; width: 100%; }
.m-word { font-size: 16px; font-weight: 600; }
.m-head { display: flex; justify-content: space-between; align-items: baseline; margin-top: 48px; }
.m-num { font-size: 12px; font-weight: 600; text-transform: uppercase; color: #6B6B6B; }
.m-valid { font-size: 12px; color: #6B6B6B; }
.m-to { margin-top: 24px; font-size: 16px; color: #6B6B6B; }
.m-to strong { color: #191919; font-weight: 600; }
.m-table { width: 100%; border-collapse: collapse; margin-top: 32px; }
.m-table td { padding: 16px 0; vertical-align: top; }
.m-table tr + tr td { border-top: 1px solid #F0F0EE; }
.m-table td:last-child { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; padding-left: 24px; }
.m-desc { font-size: 12px; color: #6B6B6B; margin-top: 4px; }
.m-included { color: #6B6B6B; }
.m-sub { padding-top: 16px !important; }
.m-total-row td { border-top: 1px solid #191919 !important; padding-top: 16px !important; font-weight: 600; }
.m-net { font-family: 'Hanken Grotesk', serif; font-size: 24px; font-weight: 600; }
.m-note { margin-top: 48px; font-size: 12px; color: #6B6B6B; }
.m-footer { margin-top: auto; padding-top: 16px; font-size: 12px; color: #ABA6A2; }

/* Brief */
.e-a4 {
  width: 794px; height: 1123px; background: #FFFEFC; color: #191919;
  font-family: 'Hanken Grotesk', 'Helvetica Neue', Arial, sans-serif;
  font-size:16px; line-height:24px; box-sizing: border-box;
  padding: 48px 48px 32px;
  display: flex; flex-direction: column;
}
.e-top { display: flex; justify-content: space-between; font-size: 12px; color: #6B6B6B; }
.e-title { font-family: 'Fraunces', Georgia, serif; font-size: 32px; font-weight: 600; margin: 24px 0 8px; }
.e-sub { font-size: 12px; color: #6B6B6B; margin-bottom: 32px; }
.e-to { font-size: 12px; color: #6B6B6B; margin-bottom: 4px; }
.e-to strong { color: #191919; font-weight: 600; font-size: 16px; }
.e-letter p { margin: 0 0 16px; max-width: 560px; }
.e-table { width: 100%; border-collapse: collapse; margin: 24px 0 16px; }
.e-table th { text-align: left; font-size: 12px; font-weight: 600; color: #6B6B6B; text-transform: uppercase; padding: 0 16px 8px 0; border-bottom: 1px solid #DEDAD3; }
.e-table th:last-child, .e-table td:last-child { padding-right: 0; }
.e-table th.num, .e-table td.num { text-align: right; font-variant-numeric: tabular-nums; }
.e-table td { padding: 12px 16px 12px 0; border-bottom: 1px solid #EFEBE4; vertical-align: top; }
.e-desc { font-size: 12px; color: #6B6B6B; font-style: italic; margin-top: 4px; }
.e-summary { width: 280px; margin-left: auto; }
.e-summary td { padding: 4px 0; font-size: 12px; }
.e-summary td:last-child { text-align: right; font-variant-numeric: tabular-nums; }
.e-summary .e-total td { border-top: 1px solid #191919; padding-top: 8px; font-family: 'Fraunces', serif; font-size: 24px; font-weight: 600; }
.e-close { margin-top: 48px; font-size: 12px; }
.e-close .sig { margin-top: 24px; font-family: 'Fraunces', serif; font-size: 24px; }
.e-footer { margin-top: auto; padding-top: 16px; border-top: 1px solid #EFEBE4; font-size: 12px; color: #A39C93; }

/* Kopfband */
.h-a4 {
  width: 794px; height: 1123px; background: #FFFFFF; color: #191919;
  font-family: 'Hanken Grotesk', 'Helvetica Neue', Arial, sans-serif;
  font-size:16px; line-height:24px; box-sizing: border-box;
  display: flex; flex-direction: column;
}
.h-band { background: #1C6870; color: #FFFFFF; padding: 32px 48px; display: flex; justify-content: space-between; align-items: flex-end; }
.h-word { font-size: 16px; font-weight: 600; }
.h-band-title { font-size: 24px; font-weight: 600; text-align: right; }
.h-band-num { font-size: 12px; opacity: 0.85; text-align: right; margin-top: 4px; }
.h-body { padding: 32px 48px 32px; flex: 1; display: flex; flex-direction: column; }
.h-meta-row { display: flex; gap: 24px; font-size: 12px; color: #6B6B6B; padding-bottom: 16px; border-bottom: 1px solid #E9E9E7; }
.h-meta-row strong { color: #191919; font-weight: 600; }
.h-to { margin-top: 24px; font-size: 16px; }
.h-to .from { font-size: 12px; color: #6B6B6B; margin-bottom: 8px; }
.h-to .name { font-weight: 600; }
.h-table { width: 100%; border-collapse: collapse; margin-top: 32px; }
.h-table thead th { background: #EAF1F2; color: #1C6870; text-align: left; font-size: 12px; font-weight: 600; text-transform: uppercase; padding: 8px 16px; }
.h-table thead th.num, .h-table td.num { text-align: right; font-variant-numeric: tabular-nums; }
.h-table td { padding: 16px; border-bottom: 0.75px solid #E9E9E7; vertical-align: top; }
.h-desc { font-size: 12px; color: #6B6B6B; margin-top: 4px; }
.h-summary { width: 300px; margin-left: auto; margin-top: 16px; border: 1px solid #E9E9E7; border-radius: 4px; padding: 16px 16px; }
.h-summary table { width: 100%; border-collapse: collapse; }
.h-summary td { padding: 4px 0; font-size: 12px; }
.h-summary td:last-child { text-align: right; font-variant-numeric: tabular-nums; }
.h-summary .h-total td { border-top: 1px solid #1C6870; padding-top: 8px; font-weight: 600; color: #1C6870; font-size: 16px; }
.h-footer { margin-top: auto; padding-top: 12px; border-top: 3px solid #1C6870; font-size: 12px; color: #6B6B6B; }

/* Struktur */
.b-a4 {
  width: 794px; height: 1123px; background: #FFFFFF; color: #191919;
  font-family: 'Hanken Grotesk', 'Helvetica Neue', Arial, sans-serif;
  font-size:12px; line-height:16px; box-sizing: border-box;
  padding: 48px 48px 32px;
  display: flex; flex-direction: column;
}
.b-head { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 24px; }
.b-word { font-size: 16px; font-weight: 600; }
.b-title { font-size: 24px; font-weight: 600; text-align: right; }
.b-card { border: 1px solid #DCDAD6; border-radius: 3px; padding: 16px 16px; margin-bottom: 16px; }
.b-cards { display: grid; grid-template-columns: 1.3fr 1fr; gap: 16px; }
.b-label { font-size: 12px; font-weight: 600; text-transform: uppercase; color: #6B6B6B; margin-bottom: 8px; }
.b-meta-grid { display: grid; grid-template-columns: auto 1fr; gap: 8px 16px; font-size: 12px; }
.b-meta-grid .k { color: #6B6B6B; }
.b-meta-grid .v { text-align: right; font-variant-numeric: tabular-nums; }
.b-table { width: 100%; border-collapse: collapse; }
.b-table th { text-align: left; font-size: 12px; font-weight: 600; color: #6B6B6B; text-transform: uppercase; padding: 0 12px 8px; }
.b-table th.num, .b-table td.num { text-align: right; font-variant-numeric: tabular-nums; }
.b-table td { padding: 8px 12px; vertical-align: top; }
.b-table tbody tr:nth-child(odd) { background: #FAF9F7; }
.b-desc { font-size: 12px; color: #6B6B6B; margin-top: 4px; }
.b-summary-card { width: 300px; margin-left: auto; margin-top: 16px; }
.b-summary-card table { width: 100%; border-collapse: collapse; }
.b-summary-card td { padding: 4px 0; font-size: 12px; }
.b-summary-card td:last-child { text-align: right; font-variant-numeric: tabular-nums; }
.b-summary-card .b-total td { border-top: 1px solid #191919; padding-top: 8px; font-weight: 600; font-size: 16px; }
.b-footer-card { margin-top: auto; font-size: 12px; color: #6B6B6B; text-align: center; }

/* Briefkopf */
.l-a4 {
  width: 794px; height: 1123px; background: #FFFFFF; color: #191919;
  font-family: 'Hanken Grotesk', 'Helvetica Neue', Arial, sans-serif;
  font-size:12px; line-height:16px; box-sizing: border-box;
  padding: 48px 48px 32px;
  display: flex; flex-direction: column;
}
.l-logo { align-self: flex-end; font-size: 24px; line-height: 32px; font-weight: 600; }
.l-from { margin-top: 48px; font-size: 12px; color: #6B6B6B; }
.l-head { display: flex; justify-content: space-between; margin-top: 8px; }
.l-info { width: 288px; }
.l-title { font-weight: 600; margin-bottom: 8px; }
.l-meta { display: flex; justify-content: space-between; padding: 4px 0; }
.l-meta .k { color: #6B6B6B; }
.l-table { width: 100%; border-collapse: collapse; margin-top: 48px; }
.l-table th { text-align: left; font-weight: 600; padding: 8px; border-bottom: 1px solid #E9E9E7; }
.l-table th.num, .l-table td.num { text-align: right; font-variant-numeric: tabular-nums; }
.l-table td { padding: 8px; vertical-align: top; }
.l-table tbody tr:last-child td { border-bottom: 1px solid #E9E9E7; }
.l-desc { margin-top: 4px; }
.l-summary { width: 288px; margin: 24px 0 0 auto; border-collapse: collapse; }
.l-summary td { padding: 4px 8px; }
.l-summary td:last-child { text-align: right; font-variant-numeric: tabular-nums; }
.l-summary .l-total td { border: 1px solid #E9E9E7; border-left: 0; border-right: 0; font-weight: 600; padding: 8px; }
.l-footer { margin-top: auto; display: flex; gap: 16px; }
.l-footer > div { flex: 1; }
</style>
