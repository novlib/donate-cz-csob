# Donate CZ – ČSOB

Add-on pluginu [Donate CZ](https://github.com/novlib/Donate-cz): platební brána **ČSOB**. Do verze 1.0.7 byla brána součástí Donate CZ, od verze 1.0.8 je samostatný plugin.

## Instalace

- **Doporučeno:** v administraci WordPressu otevřete **Donate CZ → Nastavení → Platby → Add-ony** a klikněte na **Nainstalovat a aktivovat**. Donate CZ stáhne nejnovější vydání z tohoto repozitáře a před instalací ověří jeho podpis.
- **Ručně:** stáhněte `donate-cz-csob-X.Y.Z.zip` z [vydání na GitHubu](https://github.com/novlib/donate-cz-csob/releases) a nahrajte ho v Pluginy → Instalace pluginů → Nahrát plugin.
- Potřebuje **Donate CZ 1.0.8 nebo novější**, WordPress 6.4+ a PHP 8.1+.
- Klíče a nastavení brány zůstávají v Donate CZ (**Nastavení → Platby**). Při přechodu z Donate CZ 1.0.7 se nic nenastavuje znovu.
- Aktualizace nabízí WordPress v Nástěnka → Aktualizace. Balíček se před instalací ověřuje stejným klíčem jako Donate CZ.

## Nastavení brány

Platba kartou přes **platební bránu ČSOB** (eAPI 1.9).

## 1. Údaje a klíče

1. V obchodnickém portálu ČSOB (generátor klíčů) zjistěte **Merchant ID** a vygenerujte **soukromý klíč**. Veřejný klíč nahrajte do portálu.
2. Merchant ID a soukromý klíč vložte do **Donate CZ → Nastavení → Platby → ČSOB** (klíč se uloží šifrovaně, stránka ukazuje jen otisk), nebo nastavte konstanty `DCZ_CSOB_TEST_MERCHANT_ID` a `DCZ_CSOB_TEST_PRIVATE_KEY_FILE` (a `…_LIVE_…`).
3. Veřejné klíče ČSOB (testovací i ostrý) jsou součástí pluginu, stažené z oficiálního repozitáře `github.com/csob/paymentgateway`.

## 2. Jak to funguje

- Plugin založí platbu (`payment/init`) a pošle dárce na stránku ČSOB. Návrat s platným podpisem ČSOB jen určí dar; stav plugin vždy ověří dotazem `payment/status`. ČSOB neposílá notifikace na pozadí, nedokončené platby ověřuje úloha „Kontrola nedokončených plateb“.
- Refundace: platbu, kterou ČSOB ještě nezúčtovala (obvykle do konce dne), lze jen celou stornovat. Po zúčtování funguje celá i částečná refundace.
- **Měsíční dar (OneClick)** je připravený, ale ve výchozím stavu vypnutý, dokud se neověří v testovacím prostředí ČSOB. Zapíná se v **Nastavení → Platby → Měsíční dary → ČSOB: měsíční dary (OneClick)**. Pak první platba uloží šablonu OneClick a další platby strhává plugin. OneClick musí pro obchod povolit ČSOB.

## Vývoj

Testy běží nad testovací podporou Donate CZ bez WordPressu. Vedle tohoto repozitáře musí být klon Donate CZ s nainstalovanými vývojovými závislostmi (`../Donate-cz`, nebo cesta v proměnné `DCZ_CORE_DIR`):

```
php ../Donate-cz/vendor/bin/phpunit
php ../Donate-cz/vendor/bin/phpcs
php bin/i18n.php missing
php bin/i18n.php compile
```

CI (`ci.yml`) testuje add-on proti větvi `main` Donate CZ a nejdřív ověří, že jádro má aspoň verzi 1.0.8 (API pro add-ony bran). Před sloučením nového vydání jádra do `main` jde workflow spustit ručně (Actions → CI → Run workflow) s volbou `core-ref`, například s větví vydání jádra. Vydání (`release.yml`) se testuje a podepisuje vždy proti `main`.

Vydání: zvyšte `Version:` v `donate-cz-csob.php` a `DCZ_CSOB_VERSION`, doplňte `CHANGELOG.md` a pushněte tag `vX.Y.Z`. Workflow `release.yml` balíček otestuje, sestaví, podepíše klíčem z prostředí `release` (tajemství `DCZ_SIGNING_SECRET_KEY`, stejné jako u Donate CZ) a vytvoří vydání se soubory `donate-cz-csob-X.Y.Z.zip`, `.zip.sha256` a `.zip.sig`.

## Licence

GPL-2.0-or-later, viz `LICENSE`.
