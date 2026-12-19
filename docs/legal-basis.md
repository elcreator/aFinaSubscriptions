# Legal basis

Every value or rule aFinaSubscriptions takes from a law is listed here. Code and config that depend on an entry name its ID, so searching for the ID finds every dependent place.

How sources were checked:

- *Slov-Lex* means the text was read on Slov-Lex on the date given.
- *Codex research* means an external legal research answer of 2026-12-08 that cites the official source. The owner had it checked; it is kept in the project's working notes, not in this repository.
- An entry marked **unverified** has not been checked against the official text.

Defaults chosen pending the owner's confirmation are marked **default chosen**.

## Withdrawal: classification

### LB-EU-DCD-2: digital content and digital service

- **Status:** verified (Codex research).
- **Jurisdiction:** EU.
- **Act:** Directive (EU) 2019/770 on contracts for the supply of digital content and digital services.
- **Provision:** Art. 2(1) and Art. 2(2).
- **Summary:**
  - *Digital content* is data produced and supplied in digital form.
  - A *digital service* lets the consumer create, process, store or access data in digital form, or share or otherwise interact with data uploaded or created by users.
- **Version:** OJ L 136, 22.5.2019.
- **Checked:** 2026-12-08.
- **Source:** https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=CELEX:32019L0770
- **Used in:** config `withdrawal.subscription_mode`.

### LB-CJEU-C-234-25: a dynamic streaming subscription is a digital service

- **Status:** verified (Codex research).
- **Jurisdiction:** EU (CJEU).
- **Act:** Judgment of 9 July 2026, *Sky Österreich Fernsehen*, C-234/25.
- **Summary:**
  - A streaming offer whose dynamic character goes beyond the stable provision of specified content is a digital service, not digital content under Art. 16(m) of Directive 2011/83/EU. This holds even with temporary offline downloads.
  - Paragraphs 50–52: proportionality on withdrawal need not be measured by time alone. The economic value of especially valuable content that was accessed may count.
- **Checked:** 2026-12-08.
- **Source:** https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=CELEX:62025CJ0234
- **Used in:** the default `service` of config `withdrawal.subscription_mode`; `Settings::MODES`.
- **Default chosen:** subscriptions follow the service rules. The owner confirms.

### LB-EU-COM-2021-GUIDANCE: in doubt, apply the service rules

- **Status:** verified (Codex research). This is interpretative guidance, not law.
- **Jurisdiction:** EU.
- **Act:** Commission Guidance on the interpretation and application of Directive 2011/83/EU (2021/C 525/01).
- **Provision:** the section on digital content and digital services, following recital 30 of Directive (EU) 2019/2161.
- **Summary:** Where it is doubtful whether a contract is for digital content or a digital service, the withdrawal rules for services should apply.
- **Checked:** 2026-12-08.
- **Source:** https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=CELEX:52021XC1229(04)
- **Used in:** config `withdrawal.subscription_mode`; `Settings::fromConfig()`, where any value other than `content` keeps `service`.

## Withdrawal: period and window

### LB-EU-CRD-9-1: withdrawal period of 14 days (EU)

- **Status:** verified (Codex research).
- **Jurisdiction:** EU.
- **Act:** Directive 2011/83/EU on consumer rights.
- **Provision:** Art. 9(1). For the start of the period, Art. 9(2).
- **Quote:** "a period of 14 days to withdraw". For service and non-tangible digital-content contracts, the period runs from the conclusion of the contract (Art. 9(2)).
- **Version:** the consolidated text 02011L0083-20260927.
- **Checked:** 2026-12-08.
- **Source:** https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=CELEX:02011L0083-20260927
- **Used in:** config `withdrawal.period_days`; `Settings::$withdrawalDays`; `WithdrawalWindow::state()`.

### LB-SK-CONSUMER-20-1: withdrawal period of 14 days (SK)

- **Status:** verified (Slov-Lex).
- **Jurisdiction:** SK.
- **Act:** zákon č. 108/2024 Z. z. o ochrane spotrebiteľa a o zmene a doplnení niektorých zákonov.
  - In force since 2024-07-01.
  - It repealed zákon č. 102/2014 Z. z.
- **Provision:** § 20 ods. 1 písm. a):
  - bod 2: services;
  - bod 4: digital content not supplied on a tangible medium.
- **Quote:** "14 dní odo dňa … uzavretia zmluvy, ktorej predmetom je poskytnutie služby" / "uzavretia zmluvy o dodaní digitálneho obsahu".
- **Note:** The 30 days under písm. b) apply only to unsolicited visits and sales events, not to online checkout.
- **Version:** the consolidated version in force from 2026-07-31 was read. Codex cites the version from 2026-09-27.
- **Checked:** 2026-12-08.
- **Source:** https://www.slov-lex.sk/ezbierky/pravne-predpisy/SK/ZZ/2024/108/
- **Used in:** config `withdrawal.period_days`; `Settings::$withdrawalDays`; `WithdrawalWindow::state()`.

### LB-CJEU-C-565-22: one withdrawal right per contract, not per renewal

- **Status:** verified (Codex research).
- **Jurisdiction:** EU (CJEU).
- **Act:** Judgment *Sofatutor*, C-565/22.
- **Summary:** For a continuing contract, the right of withdrawal arises once, for the original contract, and not again on each conversion or renewal. The exception is where the initial price information was not clear.
- **Checked:** 2026-12-08.
- **Source:** https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=CELEX:62022CJ0565
- **Used in:** `WithdrawalWindow`. Only the `create` period opens the window.

## Withdrawal: service rules (mode `service`)

### LB-EU-CRD-14-3: proportionate payment for a service begun on request

- **Status:** verified (Codex research).
- **Jurisdiction:** EU.
- **Act:** Directive 2011/83/EU.
- **Provision:** Art. 14(3) and Art. 14(4).
- **Summary:**
  - Art. 14(3): a consumer who expressly asked for a service to start in the withdrawal period, and then withdraws, pays an amount proportionate to what was provided up to the withdrawal. It is based on the total price, unless that is excessive.
  - Art. 14(4): the consumer owes nothing if the information was missing or there was no express request.
- **Version:** 02011L0083-20260927.
- **Checked:** 2026-12-08.
- **Source:** https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=CELEX:02011L0083-20260927
- **Used in:** `WithdrawalWindow::proRata()`; `Refunds::withdraw()`, which refunds the rest less refunds of the payment already made; config `withdrawal.subscription_mode`; lang `withdrawal_text_service`.

### LB-SK-CONSUMER-21-5: the consumer pays for what was actually provided

- **Status:** verified (Slov-Lex).
- **Jurisdiction:** SK.
- **Act:** zákon č. 108/2024 Z. z.
- **Provision:** § 21 ods. 5. The no-cost cases are in § 22 ods. 4 (Codex research).
- **Quote:** "Spotrebiteľ je povinný uhradiť obchodníkovi cenu za skutočne poskytnuté plnenie."
- **Version:** consolidated, in force from 2026-07-31.
- **Checked:** 2026-12-08.
- **Source:** https://www.slov-lex.sk/ezbierky/pravne-predpisy/SK/ZZ/2024/108/
- **Used in:** `WithdrawalWindow::proRata()`; `Refunds::withdraw()`; config `withdrawal.subscription_mode`.

### LB-CJEU-C-641-19: pro rata temporis as the starting point

- **Status:** verified (Codex research).
- **Jurisdiction:** EU (CJEU).
- **Act:** Judgment *PE Digital*, C-641/19.
- **Summary:** The proportionate amount for a subscription is in principle calculated pro rata temporis. A separately priced, separately supplied service may be taken into account. C-234/25, paragraphs 50–52, adds the value of content actually accessed.
- **Checked:** 2026-12-08.
- **Source:** https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=CELEX:62019CJ0641
- **Used in:** `WithdrawalWindow::proRata()`, which is time-based, and `Refunds::withdraw()`, which refunds what it leaves, less refunds of the payment already made.
- **Default chosen:** time only. Whether to weigh accessed content is an owner question.

### LB-EU-CRD-16-A: a service exception only after full performance (EU)

- **Status:** verified (Codex research).
- **Jurisdiction:** EU.
- **Act:** Directive 2011/83/EU.
- **Provision:** Art. 16, first paragraph, point (a).
- **Summary:** No right of withdrawal applies once the service has been fully performed. For a paid contract, performance must also have begun with the consumer's prior express consent and acknowledgement that the right is lost on full performance.
- **Version:** 02011L0083-20260927.
- **Checked:** 2026-12-08.
- **Source:** https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=CELEX:02011L0083-20260927
- **Used in:** config `withdrawal.subscription_mode`; lang `withdrawal_text_service`.

### LB-SK-CONSUMER-19-1-A: a service exception only after full performance (SK)

- **Status:** verified (Codex research quoting Slov-Lex). The Slov-Lex reading confirmed that písm. a) exists, with body 1 and 2.
- **Jurisdiction:** SK.
- **Act:** zákon č. 108/2024 Z. z.
- **Provision:** § 19 ods. 1 písm. a).
- **Quote:** "poskytnutie služby, ak … úplnému poskytnutiu služby". This applies with express consent to early performance and the declaration about losing the right after full performance.
- **Checked:** 2026-12-08.
- **Source:** https://www.slov-lex.sk/ezbierky/pravne-predpisy/SK/ZZ/2024/108/
- **Used in:** config `withdrawal.subscription_mode`; lang `withdrawal_text_service`.

### LB-SK-CONSUMER-17-10: information, declaration and express consent before early performance

- **Status:** verified (Slov-Lex).
- **Jurisdiction:** SK.
- **Act:** zákon č. 108/2024 Z. z.
- **Provision:** § 17 ods. 10.
- **Quote:** "Pred začatím poskytovania služby … vyžiadať od spotrebiteľa výslovný súhlas so začatím poskytovania služby".
- **Summary:** Before early performance, the trader must give the separate information, obtain the consumer's declaration of having been informed, and request express consent. For services, the information concerns losing the right after full performance; for digital content, losing it on start of supply.
- **Version:** consolidated, in force from 2026-07-31.
- **Checked:** 2026-12-08.
- **Source:** https://www.slov-lex.sk/ezbierky/pravne-predpisy/SK/ZZ/2024/108/
- **Used in:** `Subscriptions::checkout()` (the consent check); `Consents`; lang `withdrawal_text_service` and `withdrawal_text_content`; config `withdrawal.subscription_mode`.

## Withdrawal: content waiver (mode `content`)

### LB-EU-CRD-16-M: no withdrawal for digital content after consent (EU)

- **Status:** verified (Codex research).
- **Jurisdiction:** EU.
- **Act:** Directive 2011/83/EU.
- **Provision:** Art. 16, first paragraph, point (m).
- **Quote:** "digital content which is not supplied on a tangible medium". The exception applies once performance has begun and, for a paid contract, with all of:
  - prior express consent;
  - acknowledgement of losing the right;
  - the confirmation under Art. 8(7).
- **Version:** 02011L0083-20260927.
- **Checked:** 2026-12-08.
- **Source:** https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=CELEX:02011L0083-20260927
- **Used in:** mode `content`; `Subscriptions::checkout()`; `WithdrawalConsent`; `Consents`; `WithdrawalWindow`, which never opens a window in `content` mode.
- **Note:** One-off packs are digital content and keep this waiver. They are sold by aPaywall, not by this package.

### LB-SK-CONSUMER-19-1-M: no withdrawal for digital content after consent (SK)

- **Status:** verified (Slov-Lex).
- **Jurisdiction:** SK.
- **Act:** zákon č. 108/2024 Z. z.
- **Provision:** § 19 ods. 1 písm. m), body 1 and 2.
- **Quote:** "dodanie digitálneho obsahu, ktorý obchodník dodáva inak ako na hmotnom nosiči, ak … dodávanie digitálneho obsahu začalo a …"
- **Summary of bod 2:** The consumer gave express consent and declared being informed of losing the right. For a paid contract, the confirmation under § 17 ods. 12 písm. b) / ods. 13 písm. b) is also required.
- **Version:** consolidated, in force from 2026-07-31.
- **Checked:** 2026-12-08.
- **Source:** https://www.slov-lex.sk/ezbierky/pravne-predpisy/SK/ZZ/2024/108/
- **Used in:** mode `content`; `Subscriptions::checkout()`; `WithdrawalConsent`; `Consents`; `WithdrawalWindow`.

## Confirmation and the withdrawal function

### LB-SK-CONSUMER-17-12-B: confirmation on a durable medium

- **Status:** verified (Slov-Lex).
- **Jurisdiction:** SK.
- **Act:** zákon č. 108/2024 Z. z.
- **Provision:** § 17 ods. 12 písm. b). § 17 ods. 13 písm. b) covers off-premises contracts.
- **Quote:** "doručiť spotrebiteľovi potvrdenie o uzavretí zmluvy na diaľku na trvanlivom médiu … potvrdenie o vyhlásení spotrebiteľa podľa odseku 10 písm. b)".
- **Summary:** The confirmation is due no later than delivery or the start of the service (Codex research).
- **Version:** consolidated, in force from 2026-07-31.
- **Checked:** 2026-12-08.
- **Source:** https://www.slov-lex.sk/ezbierky/pravne-predpisy/SK/ZZ/2024/108/
- **Used in:**
  - `Consents::RECORDED_EVENT` (`aFinaSubscriptions.ConsentRecorded`), fired when the first period is accepted, that is when access starts;
  - `Consents::due()` and `Consents::announce()`, the outbox that keeps the confirmation pending until every listener took it;
  - `Consents::confirmation()`, the data for the confirmation;
  - `Mails::consentRecorded()`, the package's own listener, which mails it to the member once, and only once the consent is linked to the order of the initial period.
- **Default chosen (R02):** the package sends the confirmation itself (`mails.enabled`). The owner confirms; a site that sends it another way turns the package mails off and listens to the event.

### LB-SK-CONSUMER-20A: withdrawal through the online interface

- **Status:** verified (Slov-Lex): the provision exists and its heading was read. Its detailed duties are **unverified**. The related information duty in § 15 ods. 1 písm. f) is also **unverified**.
- **Jurisdiction:** SK.
- **Act:** zákon č. 108/2024 Z. z.
- **Provision:** § 20a, "Uplatnenie práva na odstúpenie od zmluvy uzavretej na diaľku prostredníctvom online rozhrania".
- **Quote (ods. 1):** "odstúpiť od zmluvy uzavretej na diaľku prostredníctvom online rozhrania". This includes a withdrawal function.
- **Version:** consolidated, in force from 2026-07-31.
- **Checked:** 2026-12-08.
- **Source:** https://www.slov-lex.sk/ezbierky/pravne-predpisy/SK/ZZ/2024/108/
- **Used in:** `Refunds::withdraw()` and the manager module's withdrawal form: a manager carries out a withdrawal the consumer declared, with the time it was declared. The online withdrawal function itself, the consumer's button, is the site's; `WithdrawalWindow` gives it the window and the amount, and `Refunds::requestWithdrawal()` (R03) files the declared withdrawal as an aFina refund request that a manager decides.

## Tax

### LB-SK-VAT-27-1: basic VAT rate 23 % (SK)

- **Status:** verified. The rate text was read on Slov-Lex; the amending act comes from Codex research, citing Slov-Lex and the Financial Administration.
- **Jurisdiction:** SK.
- **Act:** zákon č. 222/2004 Z. z. o dani z pridanej hodnoty. The rate was set by zákon č. 278/2024 Z. z., čl. VII, which replaced 20 with 23 effective 2025-01-01.
- **Provision:** § 27 ods. 1.
- **Quote:** "Základná sadzba dane na tovary a služby je 23 % zo základu dane."
- **Version:** read in the version in force from 2026-01-01.
- **Checked:** 2026-12-08.
- **Sources:**
  - https://static.slov-lex.sk/static/SK/ZZ/2004/222/20260101.html
  - https://www.slov-lex.sk/ezbierky/pravne-predpisy/SK/ZZ/2024/278/
- **Used in:** only as the example value 2300 of config `tax.rate_bp`. The package has no built-in rate. Reduced rates and place of supply are for the site to assess.

## Retention

### LB-SK-CIVIL-101: general limitation period of three years

- **Status:** verified (Codex research).
- **Jurisdiction:** SK.
- **Act:** zákon č. 40/1964 Zb. Občiansky zákonník.
- **Provision:** § 101.
- **Summary:** Unless the law provides otherwise, a right becomes time-barred three years after it could first be exercised. This is a reason to keep evidence, not a retention duty.
- **Version:** cited in the version in force from 2026-07-31.
- **Checked:** 2026-12-08.
- **Source:** https://www.slov-lex.sk/ezbierky/pravne-predpisy/SK/ZZ/1964/40/
- **Used in:** config `withdrawal.retention_years` (default 3); `Settings::$retentionYears`; `Consents::purge()`; `Ticker` (step `purged`).
- **Default chosen:** keep consent evidence for 3 years after the subscription ended, or after an unconcluded checkout's consent.

### LB-EU-GDPR-5-1-CE: data minimisation and storage limitation

- **Status:** verified (Codex research).
- **Jurisdiction:** EU.
- **Act:** Regulation (EU) 2016/679 (GDPR).
- **Provision:** Art. 5(1)(c) and (e).
- **Summary:** Personal data is limited to what is necessary, and kept identifiable no longer than necessary for its purpose.
- **Checked:** 2026-12-08.
- **Source:** https://eur-lex.europa.eu/eli/reg/2016/679/oj
- **Used in:**
  - `Consents`, which keeps only the opaque user id, the plan, the mode, the text version, the time, the period and the order;
  - `Consents::purge()`;
  - `PayerAddresses`, which keeps only the address fields an order needs, and `PayerAddresses::purge()` (30 days after the checkout or the subscription is over, at most 400 days without news where a payment may still come: technical choices, not legal terms);
  - config `withdrawal.retention_years`.

### LB-SK-ACCOUNTING-35-3-C: accounting documents for 10 years

- **Status:** verified (Codex research).
- **Jurisdiction:** SK.
- **Act:** zákon č. 431/2002 Z. z. o účtovníctve.
- **Provision:** § 35 ods. 3 písm. c).
- **Summary:** The specified accounting documents and records are kept for 10 years following the year to which they relate. A separate consent log is not automatically an accounting document.
- **Checked:** 2026-12-08.
- **Source:** https://www.slov-lex.sk/ezbierky/pravne-predpisy/SK/ZZ/2002/431/
- **Used in:** only referenced in config `withdrawal.retention_years`. The period orders are the shop's accounting documents and the shop keeps them; this package purges no order.

## Owner questions (default chosen)

1. **Subscriptions follow the service rules.** `withdrawal.subscription_mode = service` is the default; `content` is for offers of stable, specified content only.
2. **The pro-rata amount is time-based** (LB-CJEU-C-641-19). Should the value of content actually accessed count, as C-234/25 paragraphs 50–52 allow?
3. **The package sends the confirmation on a durable medium** (LB-SK-CONSUMER-17-12-B) itself, by mail, once the initial period has its order. The event `aFinaSubscriptions.ConsentRecorded` still carries the data for any other sender.
4. **Consent evidence is kept for 3 years after the end** (LB-SK-CIVIL-101), then purged.
5. **The withdrawal function** (LB-SK-CONSUMER-20A): R02 lets a manager carry out a declared withdrawal and refunds pro rata; the consumer's online function is the site's. Since R03 it files the withdrawal as an aFina refund request (K51d) that a manager approves or rejects; the owner decided (2026-12-10) that the manager decides these refunds. The detailed duties of § 20a and § 15 ods. 1 písm. f) are unverified.
6. **The checkout box is required in both modes.** Under the service rules, a consumer who does not ask for an immediate start could instead buy access starting after the withdrawal period; the package does not offer that.
