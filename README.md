# eMoney

Osobná appka na výdavky ako WordPress plugin. Načíta bloček z eKasy cez QR kód, triedi položky do kategórií a podkategórií, spravuje agentov (firmy a osoby) a skupiny (VÚB, Revolut, Hotovosť).

## Ako to funguje

- Appka beží na adrese `https://tvoj-web.sk/emoney/`.
- Otvorí ju len správca webu. Neprihlásený človek uvidí vlastné prihlasovacie okno v dizajne eMoney (s obmedzením 5 neúspešných pokusov za 15 minút), ostatní používatelia dostanú „nemáš prístup“.
- Dáta sa ukladajú do databázy WordPressu k tvojmu používateľovi (user meta `emoney_data`). Pri každom uložení sa odloží aj predošlá verzia do `emoney_data_prev`.
- Sken QR kódu ide cez kameru priamo v prehliadači. Kód dokladu sa pošle na tvoj server a ten sa opýta eKasy Finančnej správy (`ekasa.financnasprava.sk`). Prehliadač s eKasou nekomunikuje priamo.
- Na iPhone si appku pridáš na plochu cez Zdieľať → Pridať na plochu.

## Inštalácia cez Sync plug

- **Repozitár:** `tomin9/money`, vetva `main`, cesta prázdna
- **Cieľový priečinok:** `emoney`
- **Auto-aktivovať:** zapnuté

Plugin nie je viazaný na jeden web, adresa appky je vždy `/emoney/` na webe, kde beží.

## Presun údajov na iný web

V administrácii **eMoney → Presun údajov** (stránka `presun.php`):

1. Na pôvodnom webe stiahneš súbor zašifrovaný vlastným heslom. Je v ňom všetko z appky a voliteľne aj prístup k banke.
2. Na novom webe súbor nahráš a zadáš to isté heslo. Doterajšie údaje sa prepíšu, len keď to potvrdíš, a stav pred nahratím sa dá vrátiť.
3. Pre ďalšie prihlásenie do banky pridaj v Enable Banking k aplikácii aj Redirect URL nového webu (`https://novy-web/emoney/`).

Každý používateľ presúva len svoje údaje. Kľúč aplikácie Enable Banking presunie len správca webu. Kto má k appke prístup, sa nastavuje na každom webe zvlášť.

## Inštalácia cez WP Pusher

1. V administrácii otvor WP Pusher → Install Plugin.
2. Repozitár: `tomin9/money`, vetva `main`.
3. Zapni Push-to-Deploy, aby sa zmeny nasadzovali samy.
4. Aktivuj plugin a otvor `/emoney/`. Ak by adresa hlásila 404, ulož raz Nastavenia → Trvalé odkazy.

## Úpravy dizajnu

Zdroj appky je `src/Main.dc.html`, ten istý súbor ako v artefakte „eMoney – návrh appky“. Po zmene spusti:

```sh
cd src
./build.sh
```

Vznikne nový `assets/app.js`. Potrebuješ Node.js a Python 3.

## Obmedzenia verzie 1.0

- Offline bločky (QR kód začína `OKP`) eKasa online nevie vyhľadať. Treba ich zapísať ručne.
- Fotky bločkov sa zatiaľ neukladajú na server.
