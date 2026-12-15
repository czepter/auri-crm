# Competitor: Snappy (hiresnappy.com)

Read on 14 December 2026 from the public site: home, `/ai`, the two
`/crm-for-*` pages, `/crm-for-new-photographers`,
`/wedding-photography-workflow`, `/best-crm-for-wedding-photographers`,
`/compare/{studio-ninja,honeybook,pixieset}`, `/templates`, `/help` and six
help articles (import, contracts, packages, check-before-send, team,
sending-domain), `/terms`, `/privacy`, `/dpa`, `/subprocessors`. Nothing was
tested in a live account; every timing and figure below is the vendor's own.

## What it is

An AI CRM for wedding photographers and videographers, launched December
2026 by an Australian wedding photographer (BlkTee Media Pty Ltd). Tagline
"Your new favourite employee", H1 "The easiest CRM you'll ever own".
Studio-side only: couples get one unguessable link without login, there is
no marketplace.

The pitch is onboarding plus a drafting assistant. Give it your website URL;
it reads packages and prices and builds workflow, contract, questionnaire and
a one-page website ("Live in less than an hour"). After that Claude drafts
client mails in the studio's voice and a morning summary of what needs the
owner.

No galleries ("link your gallery provider").

## Pricing

Monthly, cap on the value of new bookings made in Snappy over the trailing
12 months:

| | Starter | Lite | Pro |
|---|---|---|---|
| AUD | 19, cap 10k | 39, cap 30k | 99, no cap |
| USD | 12, cap 7k | 25, cap 20k | 69, no cap |
| GBP | 9, cap 5k | 19, cap 15k | 49, no cap |

Also NZD and CAD; no EUR. Pro yearly is ten months' price. Starter and Lite
carry Snappy branding on client pages; Pro gets own colours and a client
subdomain.

- No fee on client payments; card payments run through the studio's own
  Stripe account, bank transfer as alternative.
- Imported, cancelled and trial bookings do not count toward the cap. Over
  the cap: 30 days to upgrade, nothing locks.
- Each plan has a monthly AI allowance; once spent, mails fall back to
  template wording. Top-up "$10".
- Trial 14 days without card, plus a free month if every setup step is done
  in the first 7 days.
- Referral: 20 % off per paying referral for as long as they stay; past five,
  cash payouts.
- Cancel any time, no refund for the running period. Data stays after
  cancellation until the owner deletes the studio.

The cap is on booked revenue, not seats or clients: a studio pays in
proportion to what it sells through the tool, and the entry price is below
any competitor they list.

## Data and legal

| | Snappy | Auri |
|---|---|---|
| Hosting, database | Sydney | EU |
| File storage | Cloudflare R2, "may be outside Australia" | EU, S3-compatible |
| Mail | Resend, Tokyo, possibly US | EU |
| AI | Anthropic, US, deleted within 30 days | none |
| Payments | Stripe, US | Stripe |
| Optional | Google Gmail/Calendar, Meta Pixel and CAPI, Google tag | – |
| DPA | processor contract, SCC Module Two, Irish law, 30-day notice on subprocessor changes | |
| E-signature record | typed name, time, IP, browser, hash of signed text | typed name, consent time, IP, user agent, SHA-256 of the document, template version (`ContractSignature`) |
| Export | spreadsheets plus PDFs of contracts and invoices | `Privacy/Actions/PackStudioExport`, per-contact DSGVO export |

The DPA with SCCs and GBP/USD prices mean they are set up to sell outside
Australia, Europe included. EU data never leaves for the US only if nobody
uses the AI or mail, which is the product.

## Feature map

✓ present, ~ partial, – absent. Auri column checked against `dev`
(6971a48a).

| Area | Snappy | Auri | Auri location |
|---|---|---|---|
| Inquiry form on studio site | ✓ | ✓ | `Crm/Actions/CaptureInquiry` |
| Date conflict on inquiry | ✓ incl. Google Calendar | ~ own shoots, closures, absences; no external calendar | `Crm/Actions/CheckDateAvailability` |
| AI-drafted first reply with packages | ✓ | – | |
| Packages per job type, shared add-ons and discounts | ✓ | ✓ catalog packages copied into quotes | `Catalog`, `Quotes/Actions/SeedQuoteFromPackage` |
| Optional extras the client ticks | ✓ | ✓ optional blocks, hour range | `Quotes/Support/QuoteRange` |
| Contract e-sign on phone | ✓ | ✓ | `Contracts/Actions/SignContract` |
| Client's yes books the date | ✓ signing books, creates invoice and workflow | ~ staff marking a quote accepted books; the client accepting in the portal does not | `Quotes/Http/Controllers/QuoteController::markAccepted` |
| Payment plan, card checkout | ✓ | ✓ Stripe installments | `Payments/Actions/CreateInstallmentCheckoutSession` |
| Payment reminders | ✓ sent automatically, outside the approval check | ✓ drafted for approval | `Automation/Actions/DraftPaymentReminders` |
| German invoice, number ranges, credit notes, VAT | – | ✓ | `Payments`, `Numbering` |
| Follow-up while client is silent | ✓ to the client, day 1/4/14/34 after inquiry | ~ to the studio, Fibonacci rungs to day 80; one client draft at quote +7 | `Crm/Actions/RemindStalledLeads`, `config/automation.php` |
| Workflow anchored to wedding date | ✓ | ✓ date-offset rules, anchored tasks | `config/automation.php`, `Crm/Actions/RescheduleAnchoredTasks` |
| Pre-launch check of every template with a sample couple | ✓ "Looks good" / "Change it" | – | |
| Global automations switch | ✓ starts off | – per rule only | |
| Questionnaires | ✓ | ✓ templates, file uploads | `Crm/Models/FormTemplate` |
| Wedding-day timeline | ✓ from questionnaire, sunset, map links, forecast | ~ manual entries, ICS export | `Crm/Models/TimelineEntry` |
| Shared day page for couple and crew | ✓ live | – | |
| Family photo list | ✓ sorted by group size and age | ~ shot list, unsorted | `Crm/Models/ShotListItem` |
| Team roles | ✓ owner, admin, member | ✓ roles, crew per shoot, availability, absences | `Crm/Actions/CrewAvailability` |
| Calendar subscription | ✓ Google, Apple, Outlook | ✓ ICS feed | `routes/admin.php:125` |
| Inbound mail into CRM | ✓ forwarding | ✓ inbound address, IMAP poll | `Engagement/Actions/IngestInboundMessage` |
| Own sending domain | ✓ DNS check in UI | ~ sender from SMTP config, reply-to in settings | `Settings/Http/Controllers/StudioSettingsController` |
| Client books a call from set hours | ✓ | – | |
| SMS / Instagram DM, one tap from phone | ✓ | – | |
| Morning briefing | ✓ AI | ✓ rule-built | `Staff/Actions/BuildMorningBriefing` |
| Ask the CRM in natural language | ✓ in-app | ~ any MCP client | `Integration/Mcp` |
| Lead source | ✓ campaign and ad | ✓ `leads.source`, staff-set; public form fills it from `utm_source` or referrer | `Crm/Models/Lead`, `Reporting/Support/BookingFunnel` |
| Ad attribution, Pixel, spend vs bookings | ✓ | – | |
| Reports | conversion, reply time, average booking | funnel, funnel times, acceptance rate, revenue, cash-flow forecast | `Reporting/Support` |
| Website builder | ✓ one page, own domain | – | |
| Import from other CRMs | ✓ raw export zip incl. contracts, packages, payment plans | ~ contact CSV, single quotes and invoices | `Crm/Actions/ImportContacts`, `Quotes/Actions/ImportQuote` |
| Galleries, guest access, favourites, ZIP | – | ✓ | `Gallery`, `apps/gallery` |
| Review request | ✓ +3 days after wedding | ✓ +14 days after delivery | |
| Public API / MCP | – | ✓ | `routes/api.php`, `routes/mcp.php` |

## Approval: same promise, different line

Both say nothing reaches a client without the studio. Snappy's line is
softer than its copy: payment reminders, contract signing links and
appointment confirmations "go as you set them up" without the check, and
Autopilot sends a mail type unattended after a chosen wait. Auri's rule 3
allows only login links, gallery downloads and codes without a send button.
Snappy's onboarding gate is the part worth having: every template is shown
once with a sample couple before automations can be switched on, and a new
job type starts not live.

## Default sequence, side by side

| When | Snappy | Auri |
|---|---|---|
| Inquiry +1, +4, +14, +34 d | mail to couple while silent | studio reminders, Fibonacci |
| Quote sent +7 d | | draft "Angebot ohne Antwort" |
| Booking | thank-you mail | |
| −6, −3, −2 mo | mails | |
| −1 mo | mail, questionnaire | questionnaire (−30 d) |
| −21 d | vendor list mail | |
| −14 d | final details task | |
| −7 d | "One week to go" | shoot reminder |
| −3 d | photo-folder task | packing list task |
| −1 d | | crew briefing |
| +3 d | review request, sneak peek to vendors | |
| +14 d | editing update | review request after delivery |
| +27 d, +1 mo | "Gallery almost ready", delivery mail | |
| +33 d | print store | album/prints after delivery (+30) |
| +1 yr | | anniversary |

Snappy fills the five months before the wedding, where Auri is silent. Auri
covers the shoot itself (crew, packing) and the year after.

## What Snappy has that Auri lacks, ranked by fit with `docs/purpose.md`

1. **The client's yes books.** Snappy turns the signature into booking,
   invoice and workflow in one event. In Auri the accepted quote is usually
   the agreement; staff marking it accepted already books, but the client
   accepting in the portal does not. Booking on portal acceptance (or on
   the last signature where a contract exists) removes the 4-click "Buchen"
   row for the common path. Smallest change on this list (#747).
2. **Setup from the studio's own website.** Read packages and prices from a
   URL into `Catalog`. Attacks the number `purpose.md` does not measure yet:
   time from sign-up to first sent quote. Commercially relevant only with
   MT-01 (#269).
3. **Client-facing silence follow-up.** A second and third `MailDraft` rung
   after `quote-no-reply` closes most of the gap with existing machinery.
4. **Drafted replies.** The approval gate already exists (`MailDraft`,
   preview, send button). A first reply filled from the inquiry, the date
   check and the matching package is the clearest AI payoff. Through MCP an
   external client can already do it; in-product it needs an EU-processed
   model to keep the README's DSGVO line.
5. **External calendar in the date check.** `CheckDateAvailability` has
   three sources and one output shape; a fourth (CalDAV or Google free/busy)
   needs no caller changes.
6. **Shared day page.** Timeline, venue links, crew and couple on one portal
   page. The data exists (`TimelineEntry`, `CrewAssignment`); the read view
   does not. Sunset is a calculation from date and coordinates.
7. **Template check before go-live.** Show each automated draft once with a
   sample client.
8. **Lead source from the form.** `leads.source` and the funnel breakdown
   already existed; the public inquiry endpoint did not fill it (#754).

Not worth copying: website builder, SMS/Instagram one-tap, booking-capped
tiers (only once MT-01 ships), eco figures, the five-month mail cadence
(rule 3 makes each mail a send button press; five more per wedding is load).

## What Auri has that Snappy will not easily match

- Galleries in the same system as the project: delivery, guest access,
  favourites feeding a task, prerelease, expiry. Snappy hands the couple to
  a third party at the moment the job is most emotional.
- German document law: Angebot with inclusions at null price, invoice
  numbering, credit notes, VAT lines.
- EU-only processing; Snappy's mail runs through Tokyo and its AI through
  the US.
- Open API and MCP. Snappy's answers are locked in its UI.

## Threat

Low in DACH today: English only, no EUR, no German invoice law, no
galleries. It sells in GBP and has an SCC-based DPA, so the EU is not out of
reach. What it changes now is the expectation: a studio that has seen a
first reply drafted in its own voice before it finished reading the inquiry
measures every CRM against that.
