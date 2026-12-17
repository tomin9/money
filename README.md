# eMoney

Osobná appka na výdavky ako WordPress plugin. Načíta bloček z eKasy cez QR kód, triedi položky do kategórií a podkategórií, spravuje agentov (firmy a osoby) a skupiny (VÚB, Revolut, Hotovosť).

## Ako to funguje

- Appka beží na adrese `https://tvoj-web.sk/emoney/`.
- Otvorí ju len správca webu. Neprihlásený človek uvidí vlastné prihlasovacie okno v dizajne eMoney (s obmedzením 5 neúspešných pokusov za 15 minút), ostatní používatelia dostanú „nemáš prístup“.
- Dáta sa ukladajú do databázy WordPressu k tvojmu používateľovi (user meta `emoney_data`). Pri každom uložení sa odloží aj predošlá verzia do `emoney_data_prev`.
- Sken QR kódu ide cez kameru priamo v prehliadači. Kód dokladu sa pošle na tvoj server a ten sa opýta eKasy Finančnej správy (`ekasa.financnasprava.sk`). Prehliadač s eKasou nekomunikuje priamo.
- Na iPhone si appku pridáš na plochu cez Zdieľať → Pridať na plochu.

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
- Napojenie na banky (VÚB, Revolut) ešte nie je. Zostatok skupín nastavíš v Účtoch ako počiatočný zostatok.
