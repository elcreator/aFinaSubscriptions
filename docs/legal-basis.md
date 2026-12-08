# Legal basis

This file lists every value aFinaSubscriptions takes from a law. Code and config that depend on an entry name its ID, so searching for the ID finds every dependent place.

An entry marked **unverified** was not checked against the official text. The owner verifies it before relying on it.

## LB-EU-CRD-9-1: withdrawal period of 14 days (EU)

- **Status:** unverified. EUR-Lex could not be fetched when this was written; the summary comes from the Slovak transposition (LB-SK-CONSUMER-20-1).
- **Jurisdiction:** EU.
- **Act:** Directive 2011/83/EU on consumer rights.
- **Provision:** Art. 9(1).
- **Summary:** The consumer may withdraw from a distance contract within 14 days without giving any reason.
- **Version relied on:** as amended by Directive (EU) 2019/2161, applicable from 2022-05-28.
- **Checked:** 2026-12-08.
- **Source:** https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=CELEX:02011L0083-20220528
- **Used in:** the default of config `withdrawal.period_days` (`config/aFinaSubscriptions.php`), `Settings::$withdrawalDays`.

## LB-EU-CRD-16-M: no withdrawal for digital content after consent (EU)

- **Status:** unverified, for the same reason as LB-EU-CRD-9-1.
- **Jurisdiction:** EU.
- **Act:** Directive 2011/83/EU on consumer rights.
- **Provision:** Art. 16 point (m).
- **Summary:** There is no right of withdrawal for digital content not supplied on a tangible medium when all of these hold:
  - performance has begun;
  - where the consumer has to pay, the consumer gave prior express consent to begin within the withdrawal period;
  - the consumer acknowledged losing the right of withdrawal;
  - the trader confirmed this under Art. 8(7).
- **Version relied on:** as amended by Directive (EU) 2019/2161, applicable from 2022-05-28.
- **Checked:** 2026-12-08.
- **Source:** https://eur-lex.europa.eu/legal-content/EN/TXT/?uri=CELEX:02011L0083-20220528
- **Used in:** `Subscriptions::checkout()` (the consent check), `WithdrawalConsent`, `Consents`, config `withdrawal`.
- **Open:** Point (m) covers digital *content*. A subscription to a digital *service* falls under the service rules instead: Art. 14(3) (proportionate payment) and Art. 16(a) (no withdrawal once the service is fully performed). See the owner questions.

## LB-SK-CONSUMER-20-1: withdrawal period of 14 days (SK)

- **Status:** verified against the consolidated text on Slov-Lex.
- **Jurisdiction:** SK.
- **Act:** zákon č. 108/2024 Z. z. o ochrane spotrebiteľa a o zmene a doplnení niektorých zákonov.
  - In force since 2024-07-01.
  - It repealed zákon č. 102/2014 Z. z., which no longer applies to contracts concluded from that date.
- **Provision:** § 20 ods. 1 písm. a):
  - bod 2: services, counted from the conclusion of the contract;
  - bod 4: digital content not supplied on a tangible medium, counted from the conclusion of the contract.
- **Quote:** "14 dní odo dňa … uzavretia zmluvy o dodaní digitálneho obsahu". Bod 2 reads "uzavretia zmluvy, ktorej predmetom je poskytnutie služby".
- **Note:** Under písm. b) the period is 30 days for a contract concluded during an unsolicited visit or a sales event. That does not apply to online checkout.
- **Version relied on:** the consolidated version in force from 2026-07-31.
- **Checked:** 2026-12-08.
- **Source:** https://www.slov-lex.sk/ezbierky/pravne-predpisy/SK/ZZ/2024/108/
- **Used in:** the default of config `withdrawal.period_days`, `Settings::$withdrawalDays`.

## LB-SK-CONSUMER-19-1-M: no withdrawal for digital content after consent (SK)

- **Status:** verified against the consolidated text on Slov-Lex.
- **Jurisdiction:** SK.
- **Act:** zákon č. 108/2024 Z. z. o ochrane spotrebiteľa.
- **Provision:** § 19 ods. 1 písm. m), body 1 and 2.
- **Quote:** "dodanie digitálneho obsahu, ktorý obchodník dodáva inak ako na hmotnom nosiči, ak … dodávanie digitálneho obsahu začalo a …"
- **Summary of bod 2:** The consumer must have done both of these:
  - given express consent to start before the withdrawal period ends;
  - declared being duly informed that they thereby lose the right of withdrawal.

  Where the consumer has to pay, the trader must also have given the confirmation under § 17 ods. 12 písm. b) or ods. 13 písm. b).
- **Note:** Services are covered by § 19 ods. 1 písm. a) instead.
- **Version relied on:** the consolidated version in force from 2026-07-31.
- **Checked:** 2026-12-08.
- **Source:** https://www.slov-lex.sk/ezbierky/pravne-predpisy/SK/ZZ/2024/108/
- **Used in:** `Subscriptions::checkout()` (the consent check), `WithdrawalConsent`, `Consents`, config `withdrawal`.
- **Open:** The package stores the consent but sends no confirmation on a durable medium. See the owner questions.

## LB-SK-VAT-27-1: basic VAT rate 23 % (SK)

- **Status:** The rate text is verified on Slov-Lex. The amending act that set 23 % is **unverified**: the version history lists 102/2024, 278/2024 and 354/2024 Z. z. for 2025-01-01.
- **Jurisdiction:** SK.
- **Act:** zákon č. 222/2004 Z. z. o dani z pridanej hodnoty.
- **Provision:** § 27 ods. 1.
- **Quote:** "Základná sadzba dane na tovary a služby je 23 % zo základu dane."
- **Version relied on:** the rate applies since 2025-01-01 (20 % before). The text was read in the version in force from 2026-01-01.
- **Checked:** 2026-12-08.
- **Source:** https://static.slov-lex.sk/static/SK/ZZ/2004/222/20260101.html
- **Used in:** only as the example value 2300 of config `tax.rate_bp`. The package itself has no built-in rate.

## Not set by this package

- **Retention periods:** none. Consents and periods are kept for as long as the subscription exists, so accounting retention follows the order system. See the owner questions.

## Owner questions

1. A membership subscription is probably a digital *service*, not digital *content*. Can the digital-content waiver (LB-EU-CRD-16-M, LB-SK-CONSUMER-19-1-M) be relied on, or does the service rule apply: withdrawal within 14 days with proportionate payment?
2. The SK waiver requires the trader's confirmation under § 17 ods. 12 písm. b) / ods. 13 písm. b). Who sends it on a durable medium, for example the order e-mail, and does it need to quote the consent time and text version that the package stores?
3. How long must consent records be kept after a subscription ends?
4. The EU entries and the amending act of the 23 % rate are unverified.
