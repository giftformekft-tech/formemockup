# Google Ads pontos vásárlásmérés – API nélkül is

A Google API nem feltétele a jó vásárlásmérésnek. Az elsődleges mérési út a böngészős Google tag: Consent Mode v2, Enhanced Conversions, egyedi tranzakcióazonosító és kosáradatok. A Data Manager API csak opcionális, tartós szerveroldali kiegészítés.

## 1. Böngészős konverzió

1. A Google Adsben nyisd meg a **Célok → Konverziók → Vásárlás** műveletet.
2. A plugin **Mockup Generator → Google Ads mérés** oldalán add meg:
   - a Google tag azonosítóját (`AW-...`);
   - a Vásárlás konverziós címkéjét;
   - a mérhető WooCommerce-rendelésállapotokat.
3. Ugyanahhoz a Purchase művelethez más plugin ne küldjön vásárlást.
4. A Google Ads Google tag beállításainál engedélyezd a felhasználó által megadott adatok használatát és a bővített konverziókat.
5. API nélküli használatnál hagyd kikapcsolva a **Szerveroldali kiegészítés** kapcsolót.

A **Purchase Label kitöltése kötelező**: címke nélkül a `send_to` csak a Google tag azonosítóját tartalmazza, így a Google Ads egyetlen vásárlást sem könyvel el konverzióként. A beállítási oldal ezt külön hibaüzenettel jelzi.

## 1/b. Hozzájárulás és kimaradt konverziók

- A consent híd (`MG_Consent_Bridge`) automatikusan felismeri a WP Consent API-t, a Complianzot, a CookieYes-t, a Cookiebotot, a Borlabs Cookie-t, az Iubendát, a Moove GDPR-t, a Cookie Notice-t és a Real Cookie Bannert, valamint bármely `dataLayer`-be írt Consent Mode frissítést. Enélkül a bővített konverziók és a szerveroldali küldés hozzájárulás híján kimaradnának.
- A köszönőoldali `purchase` megvárja a hozzájárulási döntést (legfeljebb 3 másodpercig), mert a `denied` állapotban kiküldött eseményt a Consent Mode cookie nélküli pingként továbbítja, és a később megérkező `granted` frissítéskor **nem küldi újra** – az a konverzió véglegesen modellezett maradna, bővített konverziók nélkül. Ha a látogató közben elnavigál vagy háttérbe teszi a lapot, az esemény azonnal kimegy. Korábban eldöntött hozzájárulásnál a mérés az eddiginél gyorsabb.
- Ha a rendelés a köszönőoldalon még nem mérhető állapotú (átutalás, késve visszaigazolt fizetés), a böngészős Purchase kimarad. A plugin ilyenkor first-party cookie-ba jegyzi a rendelést, és a vásárló következő oldalletöltésekor pótolja a konverziót ugyanazzal a `transaction_id`-val – a Google duplikációvédelme miatt dupla mérés nem keletkezhet. Ez API nélküli üzemmódban is működik.
- Online fizetésnél a köszönőoldal maga is kb. két percig újrakérdezi a rendelés állapotát, és a szolgáltató visszaigazolása (IPN/callback) után helyben elküldi a konverziót. Enélkül a kártyás vásárlások konverziója csak akkor érkezne meg, ha a vevő a fizetés után még egy oldalt letölt. Átutalásnál, csekknél és utánvétnél nincs újrakérdezés.
- Korábban eldöntött hozzájárulásnál a köszönőoldali `purchase` nem vár a lap betöltésére, azonnal sorba kerül.
- A rendelést csak a titkos rendeléskulccsal együtt jegyezzük meg; kulcs nélküli köszönőoldal-URL-re a pótló végpont semmit nem ad vissza.
- A pótló lekérdezés csak a `mg_pending_conv_f` jelző-cookie mellett indul, így megjegyzett rendelés nélkül a látogató oldalletöltései nem terhelik az `admin-ajax.php`-t.
- A `begin_checkout` és a `view_cart` a pénztár-, illetve kosároldal betöltésekor megy ki, klasszikus és blokkos oldalon egyaránt (a 2.45.1 előtt blokkos kosárnál és pénztárnál kimaradtak).
- A köszönőoldal soha nem kerül statikus gyorsítótárba.
- Teljes oldalgyorsítótár mellett a saját landing-cookie-nk elmaradhat; ilyenkor a kattintásazonosítót a gtag.js cookie-jaiból pótoljuk: `_gcl_aw` (gclid), `_gcl_gb` (wbraid), `_gcl_ag` (gbraid). A `_gcl_gs` a `gad_source` értékét tárolja, nem kattintásazonosító.
- Bekapcsolt szerveroldali küldésnél óránkénti önjavító futás állítja újra sorba a beragadt rendeléseket.

## 1/c. Egyezési adatok

A telefonszám a böngészős és a szerveroldali úton is ugyanazzal a szabállyal lesz E.164 formátumú (`06…`, `0036…`, `+36…` → `+36…`). Országhívó nélküli külföldi számot nem küldünk, mert hibás számmal a Google más emberhez párosíthatná a vásárlást. A szerveroldali feltöltésnél a `gmail.com` és `googlemail.com` címekből a hash-elés előtt kikerülnek a @ előtti pontok, ahogy a Google előírja – enélkül a pontot tartalmazó Gmail-címek nem egyeznének.

## 1/d. Miért mutat a WooCommerce organikus Google-t hirdetés helyett?

A WooCommerce rendelésforrás-követője (sourcebuster) a Google Ads kattintást kizárólag a `gclid` paraméterről ismeri fel. Az iPhone-ról és alkalmazásból érkező kattintások `gbraid` vagy `wbraid` azonosítót kapnak, a kattintásazonosítót levágó böngészőknél pedig csak a `gad_source` jelző marad az URL-ben. Ezeket a WooCommerce a hivatkozó oldal alapján „Organikus: Google”, hivatkozás vagy közvetlen forrásként menti – miközben a Google tag a `_gcl_gb` / `_gcl_ag` cookie-ból ugyanúgy a hirdetéshez köti a vásárlást.

A **Rendelésforrás-statisztika** ezért a WooCommerce által mentett belépő URL-t (`session_entry`) is megnézi: ha abban `gclid`, `gbraid`, `wbraid`, `gad_source` vagy `gad_campaignid` szerepel, és a rendelésen nincs UTM-címke, a rendelés Google fizetett hirdetésnek számít, a Kampányok táblában `google_cpc (gclid nélkül)` néven. Ez a korábbi rendelésekre is érvényes, mert a belépő URL eddig is mentve volt. A WooCommerce saját Eredet oszlopát nem írjuk át.

A két szám ettől még nem lesz azonos: a WooCommerce a vásárlás munkamenetének forrását menti, a Google Ads pedig a 30 napon belüli hirdetéskattintáshoz köti a vásárlást akkor is, ha a vevő később keresőből vagy közvetlenül tért vissza.

## 2. Opcionális Data Manager API

Ha a Google-fiókodban vagy a Cloud projektedben ez nem használható, ezt a teljes fejezetet hagyd ki. A böngészős vásárlásmérés ettől még aktív marad.

1. Hozz létre vagy válassz Google Cloud projektet.
2. Engedélyezd benne a **Google Data Manager API** szolgáltatást.
3. Hozz létre service accountot, és adj neki **Service Usage Consumer** jogosultságot.
4. Készíts JSON-kulcsot a service accounthoz.
5. A service account e-mail-címét add hozzá a Google Ads ügyfélfiókhoz vagy az azt kezelő MCC-fiókhoz.
6. A Google Adsben a Vásárlás konverziós művelethez kapcsold hozzá a további adatforrást, ha ez a fiókban elérhető.
7. A pluginban add meg:
   - Google Ads ügyfélazonosító;
   - szükség esetén MCC/login ügyfélazonosító;
   - a Vásárlás konverziós művelet ID-je (`ctId` az Ads URL-ben);
   - a service account JSON tartalma.
8. Először kapcsold be a **Csak validálás** módot. Hibamentes próba után kapcsold ki, majd indíts újrapróbát a diagnosztikai táblából.

## 3. Refund- és törléskorrekció

1. Hozz létre Google Ads manager (MCC) fiókot, ha még nincs.
2. Az MCC **API Center** oldalán kérj developer tokent.
3. A service accountnak a `adwords` OAuth scope használatához is legyen hozzáférése az Ads-fiókhoz.
4. Add meg a developer tokent, majd kapcsold be a korrekciókat.

A teljes refund vagy törlés `RETRACTION`, a részleges refund `RESTATEMENT` korrekciót hoz létre. A plugin a konverzió feldolgozására hagyott várakozási idő után küldi a korrekciót.

## 4. Éles ellenőrzés

Végezz legalább három külön próbát:

1. sikeres online fizetés marketing consenttel;
2. consent nélküli rendelés;
3. sikeres rendelés, majd részleges és teljes refund.

API nélküli módban az admin diagnosztikában a `browser_only` állapot és a `renderelve` köszönőoldali tag a várt eredmény. A tényleges hálózati küldést Google Tag Assistanttal ellenőrizd: a Purchase eseményben egyezzen a `send_to`, legyen egyedi `transaction_id`, valós `value`/`currency`, és a termékazonosítók egyezzenek a Merchant Center feed azonosítóival.

Helyi ellenőrzések: `php tests/measurement-test.php`, `node tests/purchase-recovery-script-test.js`, `node tests/measurement-browser-test.js` (Playwright), `tools/check-tracking.ps1` és PHP lint.

Szerveroldali küldésnél az elvárt végállapot `processed`. A `skipped_no_consent` nem technikai hiba: azt jelenti, hogy a szerveroldali felhasználóiadat-küldéshez nem volt eltárolt hozzájárulás. A böngészős Consent Mode mérés ettől még működhet modellezett, cookie nélküli módban.
