# Changelog

All notable changes to the Økoskabet WooCommerce Plugin will be documented in this file.

## Ikke udgivet

= Tillæg holder butikkens frister for varerne =

Butikkens egne frister pr. kategori eller tag (fx »frisk frugt og grønt senest
kl. 09 dagen før«) gjaldt kun, når kunden valgte en dato. Et tillæg arver
datoen fra den første ordre, så fristerne blev aldrig spurgt, og varer kunne
lægges til en levering efter deres frist. Nu holdes tillæggets varer op mod
fristerne for den første ordres leveringsdato. På butikkens egen tillægsmetode
siger kassen nej og skriver hvilke varer, leveringsdatoen og fristen, og at
kunden kan fjerne dem og lægge resten til ordren. På Økoskabets egne metoder
går ordren for sig selv med egen levering og fragt.

= Pluginet sender sine indstillinger til Økoskabet =

Pluginet sender én gang i døgnet, og et par minutter efter at en af dets
indstillinger er gemt, et billede af hvordan det er sat op: indstillingssiden,
leveringsundtagelser og frister, konti, emballagegebyr, fragtmetoderne i hver
zone, navnene på kategorier og tags og de versioner og plugins, butikken kører.
Så kan Økoskabet se opsætningen, når en butik skriver, i stedet for at bede om
skærmbilleder. API-nøgler, hemmeligheder og alt, hvis navn tyder på en kode
eller nøgle, sendes aldrig, og intet om kunder eller ordrer. Fragtmetoder fra
andre plugins sendes kun med titel, til/fra og priser.

## 1.7.1 - 2026-12-14

= Pluginet fortæller Økoskabet sin version =

Pluginet sender nu sin egen version og butikkens WordPress- og
WooCommerce-version med hvert kald til Økoskabet, så Økoskabet kan se, hvilken
pluginversion hver butik kører. Der sendes kun versionsnumre.

= Tillæg går igennem efter fristen på butikkens egen metode =

1.7.0 afviste butikkens egen tillægsmetode, også når kundens tidligere ordre
fandtes, men ikke længere kunne tage mere. Kunderne kunne derfor ikke bestille
på metoden, når leveringen var tæt på. Nu går ordren igennem som i 1.6.0, når
fristen er passeret, når ordren allerede er pakket, sendt eller leveret, når
den er annulleret, når Økoskabet ikke kender leveringen, og når Økoskabet ikke
kunne spørges. Ordren lægges ikke på den tidligere levering, og intet sendes
til Økoskabet; butikken håndterer den som den ordre, den er. En tidligere
ordre med leveringsdato, som aldrig blev booket hos Økoskabet (afventer
betaling eller fejlet booking), går også igennem på den måde.

Afvises stadig: tomt nummer, ukendt nummer eller forkert mail, et tillægs eget
ordrenummer (kunden skriver den første ordres nummer), og en ordre, der blev
sendt med butikkens egen fragt. Den sidste får nu sin egen tekst, »Ordre … bliver
ikke leveret af os, så der kan ikke lægges noget til den her«, i stedet for at
nummer og mail ikke passer sammen.

= Kassen siger hvorfor, og hvem kunden skal kontakte =

Kassen siger nu, hvorfor et tillæg ikke kommer med på den tidligere levering:
fristen med dag og klokkeslæt, at ordren er pakket, sendt eller leveret, at
den er annulleret, at leveringen ikke findes hos Økoskabet, eller at Økoskabet
ikke kunne spørges. Årsagen siges kun, når nummer og mail passer; ellers
står der »Ordrenummer og mailadresse passer ikke sammen. Tjek begge, eller
kontakt {butik}.«, ens for et ukendt nummer og en anden kundes nummer.

Beskederne i kassen siger nu »kontakt {butik}« i stedet for »kontakt
butikken« eller »kontakt os«. Det gælder også, når der ingen leveringsdage er,
når varer ikke kan leveres sammen, ved opdelt levering og ved abonnementer.
{butik} er sidens navn i WordPress, ellers »butikken«. To afvisninger, der stod
på engelsk for danske kunder (hjemmelevering uden dato, butiksafhentning uden
sted eller dato), er oversat. Når Økoskabet afviser en handling på et
abonnement under Min konto, ser kunden kun, hvem de skal kontakte; Økoskabets
fejlkode skrives i loggen.

= Ordrevægt: alle eller ingen =

En ordre sendes kun med vægt til Økoskabet, når alle varer, der sendes, har en
vægt. Mangler én, sendes ordren uden vægt, og fragtfirmaet bruger kassernes
standardvægt, så en for lav vægt aldrig når fragtfirmaet. Indstillingssiden
viser under »Varevægte«, hvor mange varer der sendes uden vægt, med op til fem
af dem som links. Tallet gemmes i ti minutter og tælles forfra, så snart en
vare gemmes, lægges i papirkurven eller slettes.

## 1.7.0 - 2026-12-08

= Batches og abonnementer under »Ekstra funktioner« =

Indstillingerne for batches og »Abonnementer gennem Økoskabet« er flyttet fra
standardindstillingerne ned under »Ekstra funktioner«. De ligger nu hver i sin
hvide boks og har hver sin gem-knap. Værdierne ligger samme sted som før, så
en butiks indstillinger følger med uden videre. Når en af boksene gemmes,
ændres kun dens egne felter, og når standardindstillingerne gemmes, røres
boksenes felter ikke.

Beskeden om, at noget er gemt, vises nu kun lige efter gemningen. Før kom
den igen, hvis siden blev genindlæst, eller standardindstillingerne blev gemt
bagefter. Det gjaldt også leveringsundtagelser, emballagegebyr, delt kasse og
butikkerne.

= Kassens layout-script kører igen i bloktemaer =

I en butik med et bloktema og den klassiske kasse stoppede kassens
layout-script med en fejl i browseren. Det er scriptet, der lægger knapperne
for normal ordre og forudbestilling ind i fragtfeltet, viser butikkens egen
overskrift over de andre fragtmuligheder og beholder det, kunden har skrevet,
ved skift mellem normal ordre og forudbestilling. WordPress' typografi gjorde
`&&` i scriptet til `&#038;&#038;`. Scriptet er skrevet om, så det ikke
længere sker. Klassiske temaer som Gaardmesters var ikke ramt.

= Abonnementer gennem Økoskabets egen motor =

Butikken kan nu sælge varer som abonnement, hvor Økoskabet styrer
abonnementet i stedet for WooCommerce Subscriptions. Det slås til under
»Abonnementer gennem Økoskabet«, og hver vare får et flueben »Abonnement
gennem Økoskabet«. På varesiden vælger kunden engangskøb eller abonnement med
de rytmer og den rabat, butikken har slået til hos Økoskabet. Første levering
betales i kassen med Frisbii Pay (Flatpay), som gemmer kortet. Når ordren er
betalt og booket, oprettes abonnementet hos Økoskabet med kortet, varerne til
den betalte pris og ordrens forsendelse som første levering. Derefter booker
Økoskabet hver levering og trækker kortet på butikkens egen Frisbii-konto, og
WooCommerce laver ingen fornyelsesordrer. Kunden springer over, holder pause,
skifter rytme og opsiger under Min konto → Abonnementer. Mod produktion kan
et abonnement kun betales med Frisbii Pays kortbetaling. Mod staging oprettes
det uden kort, så planen kan ses, før nøglerne er sat. Går noget galt, får
ordren en note, og abonnementet kan sendes igen under Ordrehandlinger. Slået
fra som standard, og varer solgt med WooCommerce Subscriptions røres ikke.

= Fragt på abonnementer =

Butikken kan sætte en fragt pr. leveringstype i Økoskabets
abonnementsindstillinger (skab, hjemmelevering, afhentning i butikken).
Økoskabet lægger den oven i hver levering, den selv trækker; den første ordre
betales som hidtil i kassen med kassens fragt. Pluginet viser fragten ved
valget af abonnement på varesiden og under Min konto → Abonnementer. Står
fragten på 0, vises intet.

= Fornyelser fra WooCommerce Subscriptions får en leveringsdato =

En fornyelsesordre fra WooCommerce Subscriptions sendes nu til Økoskabet med
en leveringsdato i stedet for at lande blandt de ubehandlede forsendelser.
Datoen ligger på abonnementets ugedag og går til abonnementets skab, som
abonnementet står nu. Er abonnementet ikke ændret, er det de samme som ved
første ordre. Er det ændret, gælder den sidste ændring. Ved hjemmelevering går
den til fornyelsens adresse. Det er den første kommende dag på den ugedag, som
butikkens leveringsdage tillader for skabet eller postnummeret, spurgt på
samme måde som kassen spørger. Kan der ikke findes en sådan dag, eller går
noget galt undervejs, sendes fornyelsen uden dato som før, og ordren får en
note om hvorfor. Et abonnement flyttet fra skab til hjemmelevering sendes
aldrig til det gamle skab. Andre ordrer uden dato sendes som før.

= Kommissionssalg fra okoskabet.dk bliver ordrer i webshoppen =

Sælger butikken varer på kommission gennem okoskabet.dk eller i Økoskabets
app, bliver hvert salg nu en almindelig ordre i WooCommerce. Varerne trækkes
fra butikkens lager, og ordren ligger, hvor butikken pakker. Ordren er betalt
(kunden har betalt Foodshipper), og leveringen er allerede booket hos
Økoskabet under salgets reference, `web-<id>` eller `app-<id>`. Pluginet
booker den derfor ikke igen. Varer, butikken selv har, får deres eget produkt
på ordrelinjen. Andre varer står med titel og pris. Fragten er Foodshipper's,
så den står til 0 kr. Kunden får sin kvittering fra Økoskabet og ingen mail
fra butikken, men butikken får sin sædvanlige mail om en ny ordre.

Økoskabet giver pluginet besked, så snart der er et salg, og pluginet henter
det med det samme. Beskeden er signeret med butikkens webhook-hemmelighed og
kræver, at »Webhook Status« er slået til. Derudover spørger pluginet selv én
gang i timen med butikkens API-nøgle, i tilfælde af at en besked ikke kom
igennem. Den timelige hentning kører med WordPress' planlagte opgaver, som kun
kører, når nogen besøger siden. En kopi af butikken (alt andet end produktion)
henter kun salg til en konto på Økoskabets staging.

Annullerer butikken ordren, annulleres salget hos Økoskabet, og kunden får
pengene tilbage.

= Staging-feltet vises, og skabsvælgeren klarer en tom skabsliste =

Feltet »Staging API« kan igen slås til og fra. Det har en forklaring, og så
længe staging er slået til, står der med rødt, at ordrer går til Økoskabets
testsystem og aldrig bliver leveret.

Er der ingen Økoskabe nær kundens adresse, står det nu i kassen, og
skabsvælgeren går ikke længere i stå som en grå boks. Kan skabene ikke hentes,
fx fordi Økoskabet afviser nøglen, beder kassen kunden prøve igen eller vælge en
anden leveringsmetode.

= Varekataloget til Økoskabet =

Pluginet sender butikkens varer til Økoskabet med navn, pris med moms
(tilbudsprisen, når et tilbud kører), lager, billede, link, kategorier og de
synlige egenskaber: alle varer én gang i døgnet, og den enkelte vare, når den
eller dens lager ændres. Det sker i baggrunden efter gemningen eller købet, så
hverken kassen eller produktsiden i admin venter på Økoskabet. Kan Økoskabet
ikke nås, sendes ændringerne igen lidt senere. En variabel vare
sendes som sine variationer. En vare, der slettes, lægges i papirkurven, ikke
længere er udgivet, er skjult eller har adgangskode, meldes som ikke til salg.

Der er ingen indstilling i pluginet. Om Økoskabet vil have kataloget, sættes
pr. butik i Økoskabets admin. Er butikken ikke sat op til det, svarer Økoskabet
nej, og pluginet sender ikke mere før næste døgns forsøg. Slår Økoskabet
butikken til, beder Økoskabet pluginet sende kataloget med det samme.

Økoskabet kan også spørge efter en vares aktuelle pris og lager. Kaldet er
signeret med butikkens webhook-hemmelighed, og »Webhook Status« skal være slået
til.

= Lager styret fra Økoskabet =

Har butikken sit lager hos Økoskabet, sender Økoskabet nu lagertallet til
butikken. Pluginet sætter det samlede antal på varen, slår lagerstyring til for
den og lader WooCommerce afgøre, om varen er på lager. For en variabel vare
gælder tallet den enkelte variation. Et tal, der er talt før det seneste, varen
har fået, springes over. Om butikkens lager styres fra Økoskabet, sættes i
Økoskabets admin. Kaldet er signeret med butikkens webhook-hemmelighed, og
»Webhook Status« skal være slået til.

= Ordrens vægt sendes til Økoskabet =

Pluginet sender nu ordrens samlede vægt med til Økoskabet, så fragtmanden kan
se, hvor mange kilo der skal hentes. Vægten er varernes vægt gange antal, med
tillæg til ordren, regnet om til gram fra den vægtenhed, butikken bruger i
WooCommerce. Er en del af en linje refunderet, tæller kun det, kunden stadig
får. Har ingen af varerne en vægt, sendes der ingen, og en vare med vægten 0
eller derunder tæller ikke med. Vægten læses, som WooCommerce selv læser den:
skriver du »1,5« i en butik med komma som decimaltegn, er det 1,5 kg (eller
hvad butikkens vægtenhed er). Bruger butikken punktum som decimaltegn,
læser WooCommerce »1,5« som 15, og det gør Økoskabet også, så skriv vægten med
punktum dér.

Over 1.000 kg sendes der ingen vægt; Økoskabet tager ikke imod mere. Det sker
typisk, når vægtenheden er kg, men vægtene er tastet i gram.

Vægten sendes med, når ordren ellers sendes: ved bestillingen og hver gang
ordren ændres, fx når en vare eller et antal ændres. Ændres vægten alene, fx
fordi en vare får en ny vægt i kataloget, sendes ordren ikke af den grund;
den nye vægt kommer med næste gang, ordren ændres. Det samme gælder ordrer
sendt før opdateringen.

En butik, der selv regner ordrens vægt ud, kan give sin egen med filteret
`oko_order_weight_g` (gram, hele ordren):

```php
add_filter('oko_order_weight_g', function ($gram, $ordre) {
	return (int) $ordre->get_meta('_min_samlede_vaegt_i_gram');
}, 10, 2);
```

Filterets svar afrundes til hele gram. Er det derefter ikke et tal fra 1 til
1.000.000, sendes der ingen vægt, og en vægt, Økoskabet allerede har, ryddes
med ordrens næste ændring. Er pluginets eget tal over 1.000 kg, får filteret
0.

= Holdbarhed og batch til følgesedlen =

Har butikken sine batches på varen, fx som et ACF-gentagelsesfelt med én
række pr. batch, kan pluginet sende dem til Økoskabet. Så kan pakkeriets
følgeseddel vise holdbarhedsdato og batch. Butikken skriver i pluginets
indstillinger, hvilket felt der har batchene, og hvad felterne for
holdbarhedsdato, antal og batchnummer hedder, samt datoens format. Alle
rækker sendes med varekataloget og på hver ordrelinje, også dem, der ikke er
flere af. Rækker med noget tilbage sendes først. Et år skrevet med to cifre
læses som 20xx, og antal skal være skrevet med tal. Batchnummer sendes kun fra et felt, butikken har peget på. Uden
opsætning sender pluginet præcis det samme som før. En ændring i batchene
sender ikke åbne ordrer igen.

= Butikkens egen tillægsmetode kræver en ordre at lægge til =

En fragtmetode, butikken har krydset af under »Fragtmetoder til tillæg til en
tidligere ordre«, kan ikke længere bruges uden en tidligere ordre at lægge
varerne på. Mangler ordrenummeret, passer det ikke til kundens mailadresse, har
ordren ingen levering hos Økoskabet, eller kan den ikke tage mere med, afviser
kassen bestillingen og siger hvorfor: kunden skal rette nummeret eller vælge en
anden fragtmetode. Før gik sådan en ordre igennem til metodens pris, uden at
blive lagt på nogen levering. Fragtmetoder, der ikke er krydset af, er uændrede.

= Mindre rettelser =

- Pluginets eget felt til tillæg viser ikke længere »(valgfri)«. På butikkens
  egen tillægsmetode kræver kassen nummeret, og teksten sagde det modsatte.
- En annulleret ordre på butikkens egen fragt, som aldrig blev sendt til
  Økoskabet, giver ikke længere en fejl i loggen. Pluginet spørger ikke
  Økoskabet om en forsendelse, der ikke findes.

## 1.6.0 - 2026-10-28

Tillægsordrer, adresseforslag og etagefelt i kassen, og pakkeriets rettelser
kommer tilbage til butikken. De nye felter i kassen er slået fra, indtil du
slår dem til i pluginets indstillinger.

= Tillægsordrer: læg flere varer på en levering, der allerede er bestilt =

Kassen kan få et nyt felt, »Tillæg til en tidligere ordre? Skriv
ordrenummeret her«. Det vises kun, når butikken slår den nye indstilling
**Spørg om tillæg til en tidligere ordre** til i pluginets indstillinger. Den
er slået fra. Har butikken allerede sit eget felt til det tidligere ordrenummer
med feltnavnet `billing_order_id`, bruges det i stedet, og pluginets felt vises
ikke — men også kun, når indstillingen er slået til. Slået fra læses ingen af
de to felter, og butikkens eget felt virker, som det gjorde i 1.5.2.

En kunde, der vil have mere med på en levering, de allerede har bestilt,
skriver den første ordres nummer i feltet. Passer nummer og mailadresse, og kan
leveringen stadig nå at tage mere, koster Økoskabets fragt 0 kr., og varerne
lægges på den levering, der findes. Butikkens egne fragtmetoder (fx GLS) koster
det, de plejer, og en kunde, der vælger dem, får ikke varerne lagt på
Økoskabets levering. Leveringen kan tage mere indtil butikkens bestillingsfrist.
Har butikken ingen frist i Økoskabets backoffice, gælder Økoskabets egen frist,
kl. 21.30 dagen før levering.

Pakkeriet ser varerne nederst på listen som »TILLÆG — …«, og leveringens note
fortæller, at der er kommet mere. Annulleres tillægget eller refunderes det
helt, tages varerne af igen, med en linje i leveringens note. Refunderes en del
af det, eller rettes varerne på det, sendes den første ordres varer igen, så
pakkeriet pakker det, kunden har betalt for.
Hæver eller afslutter Økoskabets statusbeskeder den første ordre, sker det
samme med tillæggene.

Har butikken sin egen fragtmetode til tillæg — fx en gratis »Tillæg til
igangværende ordre« — kan den krydses af under **Fragtmetoder til tillæg til en
tidligere ordre** i indstillingerne. Så kører tillægget med, når kunden vælger
den, præcis som med Økoskabets egne metoder. Det kræver, at **Spørg om tillæg
til en tidligere ordre** også er slået til.

Er leveringen lukket, eller passer nummeret ikke, siger kassen det, og ordren
fortsætter som en almindelig ordre med normal fragt. Har kunden valgt
butikkens egen tillægsmetode, siger kassen kun, at varerne ikke lægges til, og
ordren går til butikken på den metode uden at blive sendt til Økoskabet. Et
tillæg, der først betales, når leveringen er lukket, sættes på hold (se
nedenfor).

Slås indstillingen fra igen, gælder det kun nye ordrer. Tillæg, der allerede
er knyttet til en levering, sendes, tages af ved annullering og følger den første
ordre som før.

= Etage, lejlighed og dør i kassen =

En ny indstilling, **Spørg om lejlighed, etage og dør**, sætter WooCommerces egen
anden adresselinje tilbage i kassen for en butik, der har fjernet den. Den er
slået fra: skriver dine kunder etagen på gadelinjen (»Eksempelvej 12, 1. tv«),
læser Økoskabet den derfra. Får kunden to steder at skrive den, skriver nogle
den begge steder, og så afviser adresseregistret adressen.

= Ændringer i Økoskabets backoffice kommer tilbage til butikken =

Flytter pakkeriet en levering til et Økoskab, til butiksafhentning eller
tilbage til døren, ændrer datoen eller retter adressen eller modtagerens navn,
skrives det nu på ordren i WooCommerce, med en note om, hvad der er ændret. Før
blev butikkens næste rettelse af ordren sendt oven i pakkeriets. Intet om penge
ændres: hverken fragtmetode, fragt eller varelinjer. Det kommer med
statusbeskederne, så Webhook Status skal være slået til. Den samme adresse
skrevet på en anden måde, fx »Eksempelvej 12, 1. tv« på første linje eller
uden punktum efter etagen, regnes ikke som ændret og røres ikke.

= En rettelse i butikken sender kun det, der er ændret =

Retter du en ordre, der allerede er sendt, sendes kun det, du har ændret — en
omdøbt vare sender varerne, en ny adresse sender adressen. Før blev hele ordren
sendt ved hver gemning, oven i det pakkeriet havde rettet.

Åbne ordrer sendt af 1.5.0, 1.5.1 eller 1.5.2 sendes ikke igen, bare fordi
pluginet er opdateret, og heller ikke, når de får et tillæg. Gemmes sådan en
ordre første gang efter opdateringen uden at være ændret, husker pluginet, hvad
Økoskabet har, og derefter sendes kun det, der ændres. Adressen bliver, som den
blev sendt: en lejlighed, der kun står i fakturaadressen, sendes ikke bagefter.
Er den første gemning derimod en rigtig rettelse, eller er en vare på ordren
omdøbt, har fået nyt varenummer eller er slettet siden, sendes hele ordren én
gang, som før opdateringen — med lejligheden fra fakturaadressen. Ordrer sendt
af 1.4.x sendes ikke igen, når de rettes i butikken; ret dem i Økoskabets
backoffice. Nye ordrer får lejligheden med.

Afviser Økoskabet en rettelse, står det nu på ordren, med Økoskabets egen
begrundelse. Før stod det kun i en logfil.

= Webhooken finder ordren på ordrenummeret =

Statusbeskeder fra Økoskabet fandt ordren på dens interne id. I en butik med
et plugin til ordrenumre er nummer og id forskellige, og beskeden fandt ingen
ordre — eller en forkert. Nu bruges den reference, ordren blev sendt under.
Kun ordrer, som pluginet selv har sendt, kan findes på den måde, og passer
referencen på to ordrer, røres ingen af dem.

= En ordre uden leveringsdato forsvinder ikke længere =

En ordre med en af Økoskabets fragtmetoder, men uden leveringsdato, blev før
droppet uden et ord. Nu sendes den og lander blandt Økoskabets ubehandlede
forsendelser, hvor den kan få en dato, og ordren siger »uden leveringsdato«.

= Chaufføren får altid et leveringssted =

Har kunden hverken valgt et leveringssted eller skrevet en besked til
chaufføren, sendes en hjemmelevering nu med leveringsstedet »In front of the
front door« (foran hoveddøren). Før kom den uden, fx når kassens vælger ikke
blev vist.

= Varens oplysninger følger med ordren =

Tags, billede, kategorier og varens egenskaber — fx producent og
oprindelsesland — sendes nu med hver ordrelinje, så pakkeriet har dem, selv når
Økoskabet ikke kan nå ind til butikken. Af egenskaberne kommer kun dem med, der
vises på varesiden.
Linjebeløb sendes kun, når Økoskabet beder om dem (butikker, der bruger tilbud
i Track&Trace).

= Kontakt fra Økoskabet =

Indstillingerne viser under **Kontakt fra Økoskabet**, hvornår Økoskabet
sidst nåede ind til butikken med en statusbesked og et vareopslag. Det tælles
fra opdateringen, så lige bagefter står der »aldrig«, indtil den første besked
er kommet. Bliver det ved at stå der, står en firewall eller et
sikkerhedsplugin oftest i vejen. Det står der også, hvis Webhook Status er
slået fra, eller webhookens secret ikke passer.

= Mindre rettelser =

- Fluebenet **Webhook Status** kan nu slås fra. Før viste siden det som slået
  til, også når det var slået fra, og næste gemning slog det til igen.
- Skiftet mellem Normal bestilling og Forudbestilling tømmer ikke længere de
  felter, kunden har udfyldt, og knapperne lægger sig under hinanden, før
  teksten løber ud over dem på en telefon.
- Kommer Økoskabets besked om at afslutte en ordre, før betalingen er hævet,
  afsluttes ordren nu, når pengene hæves. Før blev den stående i Behandler.
- Ændres en merchants identifikator (slug), flyttes alle dens ordrer med. I en
  butik med over 200 ordrer blev nogle før efterladt med den gamle, og deres
  statusbeskeder blev afvist. Kontoen gemmes nu, før ordrerne flyttes, så en
  ordre ikke sendes igen under standardkontoen undervejs.
- Et andet plugin, der annullerer eller refunderer en ordre med ordre-id'et
  alene, giver ikke længere en PHP-fejl.
- Svarer Økoskabet, at en ordre allerede er modtaget, markeres den ikke som
  mislykket, og kunden ser ingen fejl i kassen.
- En fuldt refunderet ordre sendes ikke igen. Skal leveringen ikke ske,
  annullerer butikken ordren. Før gik den til Økoskabet uden varer.
- Rettes en ordre i butikken, mens rettelsen ikke er nået frem til Økoskabet,
  og flytter Økoskabet så fx datoen, bliver butikkens rettelse stående og
  sendes. Før skrev Økoskabets gamle kopi sig oven i den.
- En butiksafhentning uden afhentningssted, som Økoskabet flytter til et skab
  eller til døren, er ikke længere en afhentning.
- Afinstallation (Slet under Plugins) rydder pluginets midlertidige data.
  Indstillinger, konti og ordrernes oplysninger bliver, så en butik kan slette
  og installere igen uden at sætte noget op forfra.
- Offentlige ruter i kassen er strammet op (postnummer og adresse kodes, kun
  udgivne varer navngives).

= Kun ordrer med vores fragt sendes til Økoskabet =

En ordre, hvor kunden først valgte Økoskabet og så skiftede til butikkens egen
fragt, kunne beholde den dato og det skab, vælgeren havde sat. Den blev så sendt
til Økoskabet alligevel: med skab som skabslevering, uden som hjemmelevering.
Nu afgør fragtmetoden alene, om ordren er vores. Ordrer med Økoskabets egne
fragtmetoder sendes præcis som før.

= Vores interne felter står ikke længere frit i kassen =

I en kasse, der først viser fragtmetoderne, når kunden har skrevet en adresse,
stod felterne Afhentningssted, Leveringssted, Besked til chaufføren og
Forudbestilling synlige, indtil adressen var skrevet. De skjules nu altid.

= Adresseforslag i kassen =

Mens kunden skriver sin adresse i kassen, kan pluginet nu foreslå adresser fra
det danske adresseregister. Vælger kunden en, udfyldes vej og husnummer, etage
og dør, postnummer og by, så færre pakker ender på en adresse, Økoskabet ikke
kan finde.

Er den valgte adresse en ejendom med lejligheder, får kunden en liste mere,
»Vælg lejlighed«, med valget »Ingen lejlighed / hele huset«. Etage og dør
skrives i anden adresselinje, eller efter et komma på første linje, når kassen
ikke har nogen anden linje. Leveringsdatoer og Økoskabe opdateres med det samme,
fordi de afhænger af postnummeret.

Mens der ventes på forslagene, står der »Søger…«. Sender Økoskabet gader med,
før husnummeret er skrevet, står de i listen med »…« efter. Vælger kunden en
gade, udfyldes vejnavn, postnummer og by, og kunden skriver selv husnummeret.

Det er slået fra, indtil du slår det til: **Adresseforslag i kassen** i
pluginets indstillinger. Forslagene hentes gennem din egen butik med din
API-nøgle, som aldrig når ud til kundens browser. En kunde, der ser bort fra
dem, handler præcis som før, og kan adresseopslaget ikke svare, viser kassen
bare ingen forslag. Virker i den klassiske kasse, ikke i blokkassen.

= Et tillæg, der ikke når med, sættes på hold =

Et tillæg, der bliver betalt, efter at leveringen er lukket — typisk en
bankoverførsel, der markeres betalt dage senere — kan ikke komme med. Så sættes
ordren på hold, så den ikke ligner enhver anden ordre på vej, og noten siger
hvorfor. Butikken bestemmer selv: sæt den
til Behandler for at prøve igen, eller send eller refundér varerne på anden
vis. Det samme gælder, når Økoskabet afviser varerne, når den første ordre
ikke kan læses, og når et andet tillæg til samme ordre bliver lagt på i præcis
samme øjeblik. Det samme tillæg markeret betalt to gange på én gang lægges kun
på én gang og sættes ikke på hold.

= Installation kun fra en udgivelse =

README henviser ikke længere nye installationer til `main.zip`, men kun til den
seneste udgivelse.

## 1.5.2 - 2026-10-13

Hastefejl: leveringsdatoen manglede for nye kunder.

= Datovælgeren kom ikke frem =

En kunde, der lagde en vare i kurven og gik til kassen, kunne se
leveringsmåderne og knapperne Normal bestilling og Forudbestilling — men
ingen leveringsdato, og dermed ingen mulighed for at bestille. Opdaterede
man siden, kom datoen frem, og derfra blev den. Kunder, der var logget ind,
mærkede det aldrig.

Opsætningen til datovælgeren blev lagt på siden sammen med selve
leveringsrækken. Den række tegnes også, når WooCommerce genberegner
ordreoversigten undervejs — og i det øjeblik kan der ikke længere lægges
scripts på siden. En kasse, hvis første visning ikke nåede at tegne rækken,
endte derfor med en vælger, der ikke havde noget at starte på.

Opsætningen lægges nu på siden med det samme, uafhængigt af hvornår rækken
tegnes.

= Forhandler uden API-nøgle =

Ruter kurven til en forhandler, der endnu ikke har fået sin API-nøgle, falder
kassen nu tilbage til standardforhandleren. Før blev der ikke tegnet noget.

## 1.5.1 - 2026-10-11

Forudbestilling fra en periode, og dansk hele vejen rundt i indstillingerne.

= Et vindue kan nu forudbestilles =

"Levering fra (og evt. indtil) en bestemt dag" havde før kun et flueben:
enten begrænsede reglen, eller også lagde den dage oven i de normale. Nu er
der tre valg:

  - **Nej — varerne kan kun leveres i perioden.** Som før.
  - **Kun i perioden, og dagene længere ude kan forudbestilles.** Nyt. Varen
    kan sælges i dag og leveres i perioden, også når den ligger uger ude. En
    juleand, der skal afsted mellem 1. november og 18. december, kan sælges
    fra i dag.
  - **Oven på de normale dage — ingen begrænsning.** Det gamle flueben,
    uændret. Rækker, butikken allerede har gemt, læses som denne, så ingen
    opsætning skifter opførsel ved opdateringen.

Når vinduets dage rykker ind i det normale vindue, bliver de almindelige
leveringsdage af sig selv. Ingen dag optræder både som normal og som
forudbestilling.

**Bemærk:** "Gælder alle varer" på de to første valg begrænser hele
sortimentet til perioden — også varer, der aldrig kan forudbestilles, og som
dermed slet ikke kan købes. Vil du gøre alt forudbestilleligt uden at
begrænse noget, er det det tredje valg, du skal bruge.

**Vil du både kunne forudbestille almindelige varer og binde en enkelt vare
til perioden**, kræver det to regler for samme periode: en bred "oven på de
normale dage" på alle varer, og en "kun i perioden" på den vare, der skal
bindes.

= Kassen ved nu, hvornår der ikke er en almindelig ordre =

  - "Normal bestilling" skjules, når hele kurven er bundet til et vindue
    længere ude. Før blev knappen stående og svarede "Ingen leveringsdage
    tilgængelige lige nu — kontakt venligst shoppen".
  - Står der både noget, der kun kan forudbestilles, og noget, der slet ikke
    kan leveres, kom knappen "Tag en vare ud i stedet" frem over et tomt
    panel, som nægtede at gå videre. Den vises nu kun, når der er noget at
    vælge.
  - Listen under knappen viser begge veje ud, ikke kun den, der passer til
    den kasse, kunden står i: både "fjern anden, så kan resten leveres
    sammen" og "fjern grøntsagerne, så kan resten forudbestilles samlet".

= Indstillingerne =

  - Forudbestillingens knaptekster, noten og listen "Kan ikke forudbestilles"
    har fået deres egen boks. De lå inde i "Levering kun på en bestemt dag",
    og slog man den sektion fra, kunne de ikke længere redigeres — selvom de
    blev ved med at gælde.
  - 55 tekster, der stod på engelsk, er oversat: forsendelseszoner,
    funktionspriser, emballagegebyret, fragtmetodens indstillinger, import og
    eksport.

## 1.5.0 - 2026-10-08

Første udgivelse efter 1.4.2. Den indeholder også alt fra 1.4.3 til 1.4.7
længere nede — butiksafhentning, forudbestilling, emballagegebyr og de nye
fristregler — som aldrig blev udgivet hver for sig.

= Sikkerhedsrettelse i webhooken =

Webhooken fra Økoskabet er strammet op. Opdatér, også selvom intet af det
øvrige her er noget, butikken bruger.

= Vigtigt: hvornår betalingen hæves og ordren fuldføres =

Listen over hændelser under "Capture events" og "Completion events" hentes nu
fra butikkens egen Økoskabet-konto: Registreret, Klar til afsendelse, Modtaget,
I skabet, Udleveret, Fjernet — plus "Etiket printet".

De gamle valg skrives om én gang ved opdateringen:

  - **"In Shed"** blev i praksis udløst, når kunden havde fået varerne. Det
    trin hedder nu **Udleveret**, og tidspunktet er det samme som før.
  - **"Order Delivered"** ventede på en status, Økoskabet aldrig har sendt, så
    det skete aldrig. Det var standardvalget for fuldførelse. Det bliver nu
    også til **Udleveret** — så en butik, der aldrig har ændret det, får fra
    nu af sine ordrer fuldført, og med en kortbetaling som Nexi hævet,
    når kunden har varerne.

Fuldførelse kan nu slås helt fra ved at fjerne alle flueben.

= Bankoverførsel, check og efterkrav =

En ordre uden transaktions-id sendes nu til Økoskabet, når butikken sætter
den til **Behandler** — før blev en bankoverførsel aldrig sendt. På hold
holdes den stadig tilbage. Den slags ordrer bliver ikke forsøgt hævet
automatisk; de står som ubetalte, til butikken selv har set pengene.

= Pakkeriets ordrelinjer =

En variantvare sendes med forældreproduktets navn og varianten for sig
("Friske Græsæg" + "3 bakker"), og emballagegebyr og pant sendes ikke
længere med som varer, der skal pakkes.

= Producent og oprindelsesland til følgesedlen =

Hver vare sendes med de egenskaber, mærker og taksonomier, den er registreret
under. Hvilket felt der er producent og hvilket der er land, vælger butikken
hos Økoskabet under Pakkeri → Følgeseddel.

= Kundens bemærkning er kundens =

Pluginet skriver ikke længere sin egen linje ("ØKOSKABET 2026-10-01
Hjemmelevering") ind i kundens bemærkning. Datoen står i stedet i ordremailen,
på følgesedlen (PDF Invoices & Packing Slips) og som en privat ordrenote.

= Forudbestillingsgebyret følger de dage, kunden ser =

En dag, kassen viser som almindelig levering, betaler emballagegebyr — også
når en fra/til-regel strækker sig over den. En dag, der kun kan vælges som
forudbestilling, betaler forudbestillingsgebyret. Det gælder både når
visningen tælles i kalenderdage og i leveringsdage.

= Rabatkoder ved opdelt levering =

En rabatkode med en brugsgrænse bruges af den første ordre. En kode uden
grænse gælder hver levering: 100 kr rabat er 100 kr på hver ordre.

= Bricks-kasse =

Pluginet kan nu køre på en Bricks-kasse (Checkout v2). Leveringsdelen kan
placeres med `[okoskabet_levering]` eller `{do_action:okoskabet_levering}`.
Klassiske kasser opfører sig som før.

= Indstillingssiden: standard øverst, ekstra funktioner nedenunder =

"Tillad opdelt checkout" og de tre knaptekster stod nederst i hovedformularen,
under "Webhook & Betaling", hvor ingen ville lede efter dem. De har nu deres
egen sektion, **Opdelt levering**, lige under Leveringsundtagelser.

Siden er samtidig delt i to: **Standardindstillinger** øverst — forbindelsen til
Økoskabet, teksterne i kassen, webhooks — og **Ekstra funktioner** nedenunder:
leveringsundtagelser, opdelt levering, emballagegebyr og oversigten over
funktioner og priser.

Det er kun placeringen, der er ændret. Indstillingerne er gemt samme sted som
før, så en butik, der opdaterer, beholder det, den havde sat op. Sektionen har
sin egen gem-knap, og den rører kun sine egne fire felter — API-nøglen og resten
af hovedformularen kan den ikke komme til at overskrive.

= Fortryder man opdelingen, får man sin kurv tilbage =

"Annullér opdelt levering og start forfra" tømte kurven og sendte kunden ud i
shoppen. Opdelingen havde selv taget den anden leverings varer ud af kurven, så
den eneste vej ud af forløbet kostede kunden alt, hun havde lagt i.

Nu lægges varerne tilbage — både dem, der stod i kurven, og dem, opdelingen
havde gemt til næste trin — og kunden lander i kassen med hele kurven foran sig.
Har hun allerede betalt den første levering, kommer kun resten tilbage; en
betalt ordre må ikke kunne købes igen. Advarslen inden ("tøm din kurv?") er
væk, for der er ikke længere noget at advare om.

= Banneret lover ikke en bestemt dag, det ikke kan holde =

Listen over leveringer viste en dato ud for hver del: "Levering 1 (23. september
2026)". Men den dato var bare den første af flere dage, der ville fungere, og
kunden vælger selv den rigtige i datovælgeren et øjeblik senere. At skrive den
læste som en beslutning, ingen havde taget.

Nu står der "Levering 1 — Økologiske galia melon". Nummereringen og varenavnene
er der stadig; det er datoen, der er væk. Overskriften siger i stedet det, sagen
drejer sig om: **"Varerne i din kurv kan ikke leveres på samme dag"**.

Det samme gælder mulighederne under "Tøm fra kurven": "Fjern X, så kan resten
leveres sammen" — uden at udpege en dag.

Én undtagelse: har en del kun **én** mulig dag, står datoen der stadig, for så er
den en kendsgerning og ikke ét bud blandt flere. En forudbestilling er det
tydeligste tilfælde: "Forudbestilling 2 (10. december 2026)".

= Opdelt levering: kunden får to veje videre =

Når en kurv ikke kan leveres på én dag, viste kassen før kun en besked. Nu får
kunden to knapper at vælge imellem:

  - **Opdel levering i to** — kunden bestiller den første levering nu og resten
    lige efter. Det er det flow, der allerede lå i pluginet, og som nu virker
    hele vejen igennem.
  - **Tøm fra kurven** — for hver leveringsdag viser vi præcis hvilke varer der
    står i vejen, og hvad der så kan leveres hvornår: "Fjern Mælk og Ost, så kan
    resten leveres sammen den 22. september 2026". Kunden vælger én, de varer
    ryger ud af kurven, og kassen fortsætter som normalt.

Mulighederne står i den rækkefølge, der koster kunden mindst — færrest varer
først. Har kurven brug for tre eller flere leveringsdage, siger knappen "Opdel
levering i 3 leveringer" i stedet for "i to", for det ville ikke passe.

Teksten på begge knapper sætter du selv under Indstillinger. Hele funktionen er
slukket, indtil "Tillad opdelt checkout" tændes.

Hver delordre er en helt almindelig ordre og betaler sin egen fragt og sit eget
emballagegebyr. To leveringer er to ture og to kasser, så to gebyrer er det
rigtige tal — ikke en fejl.

= Forudbestilling: opdeling virker nu også på tværs af de to slags ordrer =

Trykker kunden Forudbestilling, mener de hele kurven — men det er ikke alt, der
kan forudbestilles. En kurv med cornflakes, Pak Choi og nougat ispinde svarede
før med ingenting: intet banner, ingen datovælger, ingen forklaring. Og et
forudbestillingsgebyr på 50 kr oveni.

Nu rejser den de samme to knapper:

  - **Opdel levering i to** — en forudbestilling på de varer, der kan gemmes, og
    en almindelig ordre på resten. Hver del er sin egen ordre med sin egen slags,
    sin egen dato og sit eget gebyr, og kunden betaler begge. Det er det rigtige
    tal: begge dele er virkelige.
  - **Tøm fra kurven** — muligheden for at fjerne præcis de varer, der ikke kan
    forudbestilles, så resten kan forudbestilles samlet.

Banneret siger hvad der er hvad — "Forudbestilling 1 (10. december)" ved siden af
"Levering 2 (23. september)" — for "Levering 2" om en decemberdato læses som en
meget sen levering i stedet for det, den er.

Mulighederne under "Tøm fra kurven" holder sig inden for den slags ordre, kunden
har valgt. "Fjern isen, så kan resten leveres på onsdag" ville være sandt og
ville stille og roligt tage kunden ud af den forudbestilling, de bad om. Vejen
tilbage er knappen til almindelig ordre.

Forudbestillingsgebyret opkræves ikke længere, mens kurven ingen
forudbestillingsdag har. Et gebyr for at gemme varer til en dato kræver en dato.
Kun et klart "der er ingen dag" fjerner det — kan spørgsmålet ikke besvares,
opkræves gebyret som hidtil, så butikken ikke mister det til en timeout.

= En forudbestilling gælder det besøg, den blev valgt på =

Hver visning af kassen starter som en almindelig ordre. Det er ikke nyt — feltet
til forudbestilling nulstilles ved hver sideindlæsning, netop så sidste års
juleforudbestilling ikke kommer igen af sig selv. Men banneret tegnes, før
checkout-scriptet når at rydde cookien, og læste derfor en cookie, som siden var
ved at kassere.

En kunde, der kom tilbage med en helt anden kurv, blev mødt af "Kun en del af din
kurv kan forudbestilles" om et valg fra et tidligere besøg — med
checkout-formularen gemt bag banneret og dermed uden vej tilbage.

Nu gælder en forudbestilling kun, når kunden beder om den på denne side, og aldrig
når kurven ikke indeholder noget, der kan forudbestilles. Valget følger adressen i
browseren, fordi det er en oplysning om den side, man står på.

Trykker man Forudbestilling, genindlæses siden nu (i butikker med opdelt
checkout). Det er nødvendigt: om kurven skal deles op kan ændre sig med
ordretypen, og banneret ligger over formularen, uden for alt det, WooCommerce
tegner om ved en genberegning. Før skete der ganske enkelt ingenting, når man
trykkede.

Banneret har desuden fået sin egen vej ud: **"Vælg normal bestilling i stedet"** —
et link frem for en tredje larmende knap, og et almindeligt link, så det virker
uanset om siden har JavaScript kørende.

Vælger man en mulighed under "Tøm fra kurven", som ikke længere findes — fordi
kurven eller reglerne har ændret sig, mens siden stod åben — afvises valget
stadig, men man ender ikke længere i en blindgyde med "prøv igen" på en side, der
stadig viser de gamle muligheder. Man sendes tilbage til banneret, som det ser ud
nu, med en linje om hvorfor det har ændret sig.

= Datoerne i banneret kommer nu fra Økoskabet =

Grupperingen byggede sin egen kalender på 365 dage og kørte undtagelsesreglerne
hen over den. Reglerne siger, hvilke af butikkens leveringsdage en vare må bruge;
de kan ikke sige, hvilke dage butikken kører. Hver eneste dato i banneret var
altså et gæt, der tilfældigvis overlevede reglerne.

På Gaardmesters staging var gættet dags dato. Torsdag den 17. september, is der
kun må leveres om torsdagen, og altså var den nærmeste tilladte torsdag den dag,
siden blev åbnet — en dag uden levering overhovedet. Datovælgeren længere nede på
samme side havde ret, fordi den spørger Økoskabet.

Det gør banneret nu også. Kan Økoskabet ikke spørges — intet postnummer endnu,
API'et nede — vises der intet banner i stedet for et banner med opdigtede datoer,
og en gruppe uden en rigtig dag siger det med ord frem for at låne en dato.

= Opdelingen finder færre leveringer end før =

Grupperingen ser nu på hele kurven på én gang og vælger den dag, der kan tage
flest varer med. Før faldt hver vare ned i den første gruppe, den rørte ved, og
en vare uden regler på sig kunne dermed åbne en tredje levering, hvor to var
nok — og svaret skiftede med den rækkefølge, varerne lå i kurven.

Opdelingen tager nu også højde for bestillingsfrister, så den dag, kunden bliver
lovet, er en dag der stadig kan nås.

= Leveringsinfo i kassen ligner igen et felt =

Feltet til leveringsinfo og "Besked til chaufføren" ligger inde i kassens
ordreoversigt, og den tabel er i de fleste temaer sat op til det, den plejer at
indeholde: priser. Centreret, fed, højrestillet. Teksten over dropdownen fik den
formatering, dropdownen stod smal og venstrestillet under den, og resultatet så
i stedet ud som om noget var gået i stykker.

Nu står etiketten på sin egen række, og feltet fylder tabellens fulde bredde.
Dropdown og notefelt er ens: samme bredde, samme ramme, samme afrunding, samme
afstand. På mobil er skriften stor nok til, at iOS ikke zoomer ind, når kunden
trykker i feltet.

Det er ren præsentation — hvad der sendes med ordren, og hvordan "Andet" folder
notefeltet ud, er uændret. Rettelsen ligger ét sted i stedet for spredt ud i
opbygningen af felterne, og den overlever WooCommerces genberegning af kassen.

= Leveringsundtagelser kan vendes om =

Hver regel — faste ugedage, en enkelt dag, fra/til og bestillingsfrister — har
fået et flueben: **"Gælder alle andre varer end de valgte"**. Med flueben dækker
reglen præcis de varer, der ikke har nogen af de valgte kategorier og tags. Så
"alt andet end frost leveres kun om onsdagen" er én regel i stedet for en liste
over alle de øvrige kategorier.

En regel uden noget valgt dækker ingenting, med eller uden flueben. En halvfærdig
regel skal ikke kunne lukke hele butikken ned.

Regler, der er gemt før dette, betyder præcis det samme som før.

## 1.4.7 - 2026-08-29

= See what your Økoskabet features cost =

A new panel under Settings lists the Økoskabet features your shop has, whether
each one is on, and what Økoskabet charges you for it — a flat price, or one
line per step when it is a volume ladder. It is your own agreement with
Økoskabet, not the shipping your customers pay.

Features are switched on and off in Økoskabet's back office rather than here,
so the same answer holds whether you sell through WooCommerce, Shopify or the
API directly. Where Økoskabet has locked a feature, the panel says so and why.

If Økoskabet cannot be reached the panel shows the last prices it saw, dated,
rather than an empty table — and if there are no priced features yet, it says
that too. Neither affects your deliveries.

## 1.4.6 - 2026-08-26

= Packaging fee =

The plugin can now add a packaging fee to the order itself, so shops no longer
need a separate fee plugin for the box, the cool packs and the packing. Set it
up under Settings, below the delivery exceptions.

The fee is a list of rules read from the top down, and the first one that fits
the cart wins — so a shop can charge one amount when the order needs an
insulated box and another when it doesn't:

  1. "Emballage (frost)" — categories: Frost — 45 kr
  2. "Emballage" — nothing selected — 28 kr

Every cart pays exactly one fee, and a cart matching no rule pays nothing. Each
rule can be attached to product categories or tags (picking a category includes
its sub-categories; one matching product in the cart is enough), limited to
particular delivery methods, and priced either as a fixed amount or with a
ladder using the same "from = price" lines the shipping methods already use, so
the fee can shrink or disappear on bigger orders.

= Coupons can make the packaging free =

Coupons have a new "Gratis emballage" tick, next to WooCommerce's own "Allow
free shipping". It is deliberately separate: a shop can hand out free delivery
without also giving the box away.

= Notes =

The fee is a cart fee, not shipping, so an ordinary free-shipping coupon leaves
it alone and it is charged once per order. With split checkout each part-order
carries its own fee, which matches the real cost: two deliveries mean two
boxes.

## 1.4.5 - 2026-08-25

= The shop's order number now reaches Økoskabet =

The order id was being sent under a name Økoskabet doesn't read, so the
"Webshop order" column stayed empty. It now sends the two fields Økoskabet
actually keeps: the bare number to search on, and the reference as the shop
prints it.

= Turning off the staging API works again =

An unchecked checkbox is absent from WordPress's saved settings rather than
false, so switching "Staging API" off never reached the stored merchant. A shop
that had once used staging kept calling it with a production key, and every
delivery method disappeared from the checkout.

## 1.4.3 - 2026-08-25

= Butiksafhentning (store pickup) =

Merchants who have store pickup enabled in Økoskabet's back office can now
offer it at checkout. The customer picks which of the shop's pickup locations
to collect from and which day to collect on; the days come from the location's
own collection days, not from the delivery regions. Collection is free by
default. The opening hours are the shop's own to state — write them in the
shipping method's Description field and WooCommerce shows them under the
method.

= Cutoff rules =

Products can now close for ordering earlier than the merchant's normal cutoff.
Each rule names a category and/or tag, a number of days before delivery, and a
time of day, so fresh produce and dairy can each have their own deadline. When
several rules apply to one basket the earliest deadline wins. Cutoffs apply to
a collection exactly as they do to a delivery.

= Delivery dates =

Past dates are never shown. A weekday rule combined with a from-date no longer
loses the dates it should keep. How many delivery days to show is configurable,
either as a number of days or a calendar window. A basket with several products
only offers dates every product can make.

= Shipping fee ladder =

Shipping methods take a tiered price — "0 = 99 / 500 = 69 / 1000 = 49 /
2000 = 0" — set per WooCommerce shipping zone, with a switch for whether the
amounts include VAT. A line that isn't a pair of numbers is ignored rather
than read as "free from 0".

= Also =

The order sent to Økoskabet now carries the shop's own order number alongside
the unchanged shipment reference, so merchants can search for a shipment by
the number they see in WooCommerce. Saving the merchant settings now clears
the cached shipping-method lookup, so a corrected API key takes effect at once
instead of after five minutes.

## 1.4.2 - 2026-05-20

= Show the fulfilling merchant on the admin order page =

The "Økoskabet" panel on the WooCommerce admin order screen now shows
which merchant fulfilled the order, right next to the existing shed
ID / delivery date / delivery location lines:

> Økoskabet merchant: Express Copenhagen (express-cph)

The label is the human-readable merchant name and the parenthesised
slug is the stored merchant ID — the same value used in
`_okoskabet_merchant_id` order-meta, per-merchant webhook URLs and
the merchants table. Showing both at once makes it possible to triage
webhook failures against Økoskabet's dashboard without bouncing
through Tools → Order meta.

The merchant is resolved via `Merchant_Router::resolve_for_order()`,
which prefers the stamp written at `woocommerce_checkout_create_order`
time over a fresh re-resolution from line items — matching the source
of truth used by webhook routing. Pre-1.4.0 orders without a stamp
fall back to line-item resolution and display whatever merchant they'd
route to today.

### Files modified

- `functions/functions.php` —
  `my_custom_checkout_field_display_admin_order_meta` queries the
  router and prints the resolved merchant before the existing
  Økoskabet meta lines.

## 1.4.1 - 2026-05-20

= Per-merchant shipping-zone restriction =

Each merchant can now declare a list of WooCommerce shipping zones it
operates in (e.g. an "Express" merchant that only covers Copenhagen).
Carts shipping outside a merchant's declared zones fall back to the
default merchant — combined with the existing mixed-cart rule this
means a customer outside the Express zone gets the same standard
delivery they would have had pre-1.4.0.

### How it works

1. **Per-merchant configuration.** The merchant edit form (in the
   multi-merchant UI) has a new "Restrict to shipping zones" multi-
   select listing every WooCommerce shipping zone, including the
   special "Rest of the World" pseudo-zone (id 0). Empty selection =
   unrestricted (the pre-1.4.1 behaviour). The default merchant's
   field is disabled — by design, it's the cart-wide catch-all and
   must handle every zone.
2. **Zone-aware routing.** `Merchant_Router::resolve_for_products()`
   takes a new optional `?int $shipping_zone_id` argument. Products
   whose natural merchant has a non-empty `shipping_zones` list that
   doesn't include this zone get downgraded to routing to the default
   merchant. Passing `null` skips zone filtering entirely, preserving
   the pre-1.4.1 behaviour for callers without a destination (which is
   what `resolve_for_products` does when called with no second argument).
3. **Live zip-code updates at checkout.** WC's checkout JS fires
   `update_order_review` AJAX on every zip-code change, which updates
   the WC customer session and then fires the `updated_checkout`
   jQuery event. The plugin's Svelte component re-hits `/sheds` and
   `/home_delivery` from that event with the freshly-typed zip as a
   query parameter, and the REST endpoint computes the matching zone
   from the explicit zip plus the session's country/state — so a zip-
   code change immediately re-routes the cart to the correct merchant
   for the new destination.
4. **Order stamping uses the order's own destination.**
   `okoskabet_woocommerce_plugin_stamp_merchant_on_order` derives the
   zone from `$order->get_shipping_*()` rather than `WC()->customer`,
   so programmatic order creation (REST API, admin "Add order",
   subscription renewals) still stamps the correct merchant when zone
   restrictions are in play.

### Files modified

- `integrations/Merchants.php` — `shipping_zones` field on every
  merchant record, sanitised by `sanitize_zone_list` (keeps 0,
  drops negatives and non-numerics). New `available_shipping_zones()`
  helper returns `[id => name]` for the admin UI. The default
  merchant's `shipping_zones` is force-cleared on save as a belt-
  and-braces against the disabled field being bypassed.
- `integrations/Merchant_Router.php` — `shipping_zone_id_for_destination`
  (public, takes country/state/postcode triple),
  `current_shipping_zone_id` (reads `WC()->customer`),
  `shipping_zone_id_for_order` (reads `$order`),
  `merchant_matches_zone` (public; empty list = always matches).
  `resolve_for_products` takes an optional zone, threads it through
  the per-product loop, and reports a new `zone_filtered_out` map for
  the frontend.
- `rest/OkoRest.php` — `resolve_request_zone()` helper builds the
  destination from the live `zip` query param + `WC()->customer`
  country/state. `resolve_request_merchant()` passes the zone through
  to `Merchant_Router::resolve_for_products()`. `cart_resolution`
  accepts an optional `zip` parameter and returns the resolved zone
  plus `zone_filtered_out` so the frontend can explain what happened.
- `functions/functions.php` — order stamping derives zone via
  `Merchant_Router::shipping_zone_id_for_order($order)`.

### Tests added

- `tests/wpunit/integrations/MerchantsTest.php` — `shipping_zones`
  normalisation (keeps 0 as a legitimate WC zone, drops negatives /
  non-numerics, dedupes).
- `tests/wpunit/integrations/MerchantRouterTest.php` —
  `merchant_matches_zone` for empty / matching / non-matching zones,
  the full `resolve_for_products` zone-filter fallback path (cart
  with only a zone-restricted merchant's product, shipping outside
  its zones → falls back to default and records the downgrade in
  `zone_filtered_out`), and that passing `null` for the zone disables
  filtering entirely.

## 1.4.0 - 2026-05-15

= Multi-merchant support =

The plugin can now talk to more than one Økoskabet merchant from the
same WooCommerce installation, and decides which merchant fulfils each
order from cart contents — end to end.

### What's new

1. **Merchants registry.** A new "Økoskabet merchants" section in the
   plugin settings page lets shop managers create and manage any number
   of merchant records. Each merchant has its own API key, webhook
   secret, staging-flag, shipping descriptions, payment-gateway choice,
   capture/completion event lists, optional product-category and
   product-tag routing rules, and a numeric priority for tie-breaking.
   The first merchant is seeded automatically from the legacy settings
   the very first time WP-Admin is loaded after upgrading — your
   existing API key, webhook secret and event configuration move into a
   "Default merchant" record without you having to do anything.

2. **Cart-to-merchant routing.** A new `Merchant_Router` decides which
   merchant should handle each cart with simple, predictable rules:

   - **Per-product:** each product resolves to a merchant by checking
     (1) its own `_okoskabet_merchant` override, (2) per-merchant
     category/tag rules with priority tie-breaking, then (3) the
     default merchant.
   - **Per-cart:** if EVERY item in the cart resolves to the same
     merchant, that merchant handles the order. The moment a cart
     contains items from more than one merchant — for any reason —
     the whole cart falls back to the **default merchant**. Mixed
     carts are never blocked and never split across merchants.

   This makes additional merchants strictly opt-in: a non-default
   merchant only handles orders where the customer is shopping wholly
   within that merchant's product range. Everything else is delivered
   by the default merchant, exactly as before.

   (1.4.1 adds an additional shipping-zone filter on top of these
   rules — see the 1.4.1 entry above.)

3. **End-to-end binding.** Once a cart resolves to a merchant, every
   downstream call uses that merchant's credentials and configuration:

   - Sheds, home-delivery dates and delivery-location options fetched
     for that merchant.
   - Shipping-method descriptions and "standard display window" come
     from that merchant.
   - Order submission (`POST /shipments/`) goes to that merchant's
     base URL with that merchant's API key.
   - Webhook callbacks come back in on a per-merchant URL (each
     merchant has its own signing secret) and are checked against the
     order's recorded merchant — a webhook for merchant A can never
     mutate an order owned by merchant B.

4. **Per-merchant webhook URLs.** Each merchant exposes a dedicated
   webhook URL at `…/wp-json/wp/v2/okoskabet/webhook/<merchant_id>`.
   The legacy `…/webhook` URL keeps working and is treated as an alias
   for the default merchant, so upgrading does not require you to
   reconfigure Økoskabet's webhook settings — but new merchants get
   their own URLs to keep secret-handling cleanly isolated.

5. **Cart-resolution endpoint.** A new read-only REST endpoint
   `GET /wp-json/wp/v2/okoskabet/cart_resolution` reports which
   merchant a cart routes to, plus informational `is_mixed` and
   `fell_back_to_default` flags so the frontend can show context like
   *"this cart will be handled by the default merchant because it
   contains items from multiple merchants"*. No sensitive data leaks.

### Backward compatibility

- Existing single-merchant installs are upgraded in-place via a
  one-shot migration (`seed_default_merchant_v1`) that runs on the
  first WP-Admin load after upgrade. The migration creates a "Default
  merchant" from your existing API key, webhook secret, staging flag,
  descriptions, payment-gateway choice and event lists. No manual
  reconfiguration is needed.
- The legacy webhook URL (`…/webhook` without a merchant ID) keeps
  routing to the default merchant indefinitely.
- Orders created before the upgrade have no recorded merchant; the
  webhook handler treats them as belonging to the default merchant
  for compatibility.
- **Single-merchant UX is preserved unchanged.** Sites with one
  Økoskabet merchant — the vast majority — see the same settings
  page as they did in v1.3.x: API key, webhook secret, staging
  flag, descriptions, payment gateway, and capture/completion
  events all on one CMB form at the top. These fields are a facade
  over the default merchant record; admins never see the multi-
  merchant management UI, the merchants table, or the "Default
  merchant"/"merchant ID"/"priority"/"routing rules" terminology
  unless they opt in by clicking *"+ Add another Økoskabet
  merchant"* or by configuring a second merchant. The datamodel
  is unchanged either way — the toggle is purely UX.
- Global fields (display option, delivery-location dropdown, webhook
  master switch, hide-WC-order-comments, split-checkout-enabled) stay
  in the legacy form regardless of mode.
- The existing `Split_Checkout` integration is unchanged from its
  pre-1.4.0 behavior: it splits a cart when items have conflicting
  delivery dates. Multi-merchant routing never adds a split.

### Security model

- Each merchant has its own webhook secret. The per-merchant URL
  identifies the merchant up front; only that merchant's secret is
  ever used for the HMAC comparison — the plugin never tries multiple
  secrets against an incoming webhook.
- Order-to-merchant binding is recorded in order meta at
  `woocommerce_checkout_create_order` time, so a later cart-meta or
  category-mapping change cannot accidentally re-route an existing
  order. Webhooks for an order are rejected with HTTP 403 if the
  merchant in the URL doesn't match the order's recorded merchant
  (defence-in-depth against cross-merchant tampering).
- Merchant IDs are strict `sanitize_key()` slugs (lowercase
  alphanumeric + `_` and `-`) and are validated against the registry
  before being interpolated into REST routes, HTML attributes or SQL
  queries.
- All admin actions are protected by nonces plus the
  `manage_woocommerce` capability. API keys and webhook secrets are
  rendered as `<input type="password">` and never echoed outside form
  values.
- Renaming a merchant ID rewrites every product-meta reference and
  every order-meta `_okoskabet_merchant_id` stamp so per-product
  routing overrides don't silently fall back to the default merchant
  and existing orders' webhooks don't start failing the
  merchant-mismatch check (HTTP 403). The order-meta rewrite is
  HPOS-aware: it goes through `wc_get_orders()` and
  `$order->update_meta_data()` rather than a raw `wp_postmeta`
  UPDATE, so it works correctly on stores that have HPOS enabled.
- Switching the default merchant surfaces an inline warning about
  the legacy `…/okoskabet/webhook` URL now verifying against a
  different merchant's secret — Økoskabet's webhook configuration
  needs to be updated to match (or moved to the per-merchant URL)
  to avoid 401 failures.

### Files added

- `integrations/Merchants.php` — registry, admin UI, AJAX test-connection
- `integrations/Merchant_Router.php` — routing pipeline
- `integrations/Product_Merchant_Meta.php` — per-product override metabox

### Files modified

- `rest/OkoRest.php` — every endpoint resolves a merchant first;
  per-merchant webhook route added; cart_resolution endpoint added
- `functions/functions.php` — order creation stamps the merchant on
  the order; shipment submission and cancellation use the order's
  merchant credentials; checkout JS payload exposes the merchant.
  The merchant-stamp hook falls back to the order's own line items
  when `WC()->cart` is empty (REST API, admin "Add order",
  subscription renewals).
- `integrations/Upgrades.php` — seed-default-merchant migration
- `backend/views/settings.php` — renders the legacy single-merchant
  CMB form by default and mirrors the default merchant's values
  into the option row before CMB reads it; only hides the
  merchant-scoped fields once the admin opts into multi-merchant
  mode (count > 1 or `?oko_show_merchants=1`)

### Performance

- `Merchants::get_config()` is now memoised per-request. Calls from
  `Merchant_Router` no longer pay the `merge_with_defaults()` cost
  on every product lookup; `save_config()` refreshes the cache;
  tests can call `purge_config_cache()` to reset between cases.

### Tests added

- `tests/wpunit/integrations/MerchantsTest.php` — normalisation,
  default-id fallback when the stored ID is stale, request-cache
  semantics, legacy-options mirror, single-↔-multi mode toggle,
  seed-default-merchant migration idempotency.
- `tests/wpunit/integrations/MerchantRouterTest.php` —
  `resolve_for_products` for empty / single / mixed carts, plus the
  per-product override path including the "override targets a
  merchant that doesn't exist" fall-through.

## 1.3.6 - 2026-05-08

= Security and code-review hardening =

Five fixes from the post-1.3.5 review:

1. **API key no longer leaks in the settings page.** The `_api_key`
   field is now `<input type="password">`, matching the existing
   webhook-secret field. The webhook-instructions panel no longer
   interpolates the configured API key into the rendered HTML at all
   (it previously appeared in `<code>` and `<pre>` blocks in plain
   text).

2. **Webhook docs rewritten to match the implementation.** The
   instructions now describe the actual auth scheme — HMAC-SHA256 of
   the raw request body, sent as the `X-HMAC-SHA256` header, signed
   with the Webhook Secret field — instead of the misleading
   "Authorization: <API key>" the previous text suggested. The 401
   response description was updated correspondingly.

3. **Checkout validation no longer mutates `$_POST`.** Clearing the
   stale `_billing_okoskabet_shed_id` for home-delivery orders now
   happens on `woocommerce_checkout_create_order` against the order
   object (HPOS-safe), not by writing to the superglobal mid-validation.

4. **Split-checkout AJAX nonce is bound to the WC session.** Generic
   nonces shared across all anonymous browsers are replaced by per-
   session nonces (action key `oko_split_<customer_id>`), closing a
   guest CSRF window on `wp_ajax_nopriv_oko_start_split` /
   `oko_resume_split`. Guest checkout flow is unchanged.

5. **HMAC mismatch log no longer prints the expected signature.** Only
   the received header is logged on rejection.

## 1.3.5 - 2026-05-07

= Better thank-you transition between split orders =

In 1.3.4 the "Book next delivery now" banner appeared below the order
details on the thank-you page. Customers had to scroll to find it,
which made it easy to miss the fact that they still had another order
to place.

This release:

1. **Moves the banner above the order details** by hooking
   `woocommerce_before_thankyou` (priority 5) instead of
   `woocommerce_thankyou` (priority 20). The banner is now the first
   thing the customer sees after placing their order.

2. **Promotes the banner visually**:
   - A "Step N of M completed" progress badge at the top
   - A larger, bolder headline
   - The next delivery's date and items shown in a contrasting white
     box for clarity
   - A full-width red "Book next delivery now" CTA button matching
     the conflict banner's styling on checkout
   - A subtle help line below: "You can also scroll down to see your
     order confirmation first" — so customers who want to verify
     their just-placed order know that's still possible

3. **Code review pass.** Manual review of the entire plugin codebase
   for common WordPress / WooCommerce mistakes. No issues found in
   any of the integrations modified by 1.3.x. One pre-existing dead
   code path in `backend/ImpExp.php` was noted (settings import/export
   never registered in the classmap, plus a `json_decode` without
   `, true`) — left alone since it's not currently active and a fix
   would risk activating untested code.

## 1.3.4 - 2026-05-07

= UI polish on conflict banner =

Three changes based on first-customer feedback:

1. **Hide the rest of the checkout form while the banner is up.**
   Previously the customer saw the banner AND a fully-rendered checkout
   form (billing/shipping fields, "Place order" button, the legacy
   "no available dates" notice in the order-review table). Now the form
   is hidden until the customer has continued — they see only the
   banner, with no distractions.

2. **Bigger, always-visible CTA button.** The 1.3.3 version disabled the
   button until the checkbox was ticked, which made it small and easy
   to miss. The button is now full-width, prominent, and always
   clickable. If the customer clicks without ticking the checkbox, the
   checkbox row gives a brief shake animation and an inline error
   appears under the button.

3. **Inline error messaging** instead of `alert()`. Errors from the
   server are shown in a small text under the button rather than as
   a popup that interrupts the flow.

## 1.3.3 - 2026-05-07

= Bugfix: split-banner button did nothing on click =

The split-banner's "Continue with delivery N of M" button silently
failed to do anything. Symptom: clicking the button after ticking the
checkbox produced no AJAX request, no error, no reload.

Root cause: the inline `<script>` attached event listeners directly to
the banner's elements (`#oko-split-ack`, `#oko-split-continue`).
WooCommerce re-renders the entire checkout form on every checkout-update
event (shipping change, address change, etc.), which removes the banner
markup AND its listeners. The listeners only worked on the very first
render before any WC update fired.

Fix: switch to event delegation on `document`. Listeners survive any
number of checkout re-renders. Also added `console.log` calls on the
client side so the next time something silently fails, the browser
console will show exactly what happened.

## 1.3.2 - 2026-05-07

= Bugfix for split checkout AJAX flow =

When the customer clicked "Continue with delivery 1 of N", the AJAX
endpoint did not always reduce the cart on the server side. This caused
the page reload to show the full cart still — with the conflicting items
intact and the "no available delivery dates" message still visible.

Three fixes:

1. **AJAX handler now force-initialises WC session and cart** before
   touching them. WordPress's AJAX endpoints don't always have
   `WC()->session` bootstrapped for guest users.
2. **Cart changes are now explicitly persisted** to the session before
   the AJAX response returns. WC's auto-save on shutdown was sometimes
   not firing reliably in AJAX context.
3. **Detailed debug logging** added on every step of the split flow
   (gated behind `WP_DEBUG`). When something goes wrong the next time,
   we'll have a clear trail in `debug.log` showing exactly where.

## 1.3.1 - 2026-05-07

= Polish for split checkout =

Fixes three issues found during initial testing of 1.3.0:

**Feature toggle.** Split-checkout is now opt-in via a new "Allow split
checkout" setting (default: OFF). When OFF, the plugin behaves exactly
like 1.2.18 — the legacy "remove an item to get more delivery options"
explanation is shown in the dates dropdown, and customers cannot place
the order until they've reduced the cart to a compatible set. When ON,
the new split-banner takes over and the legacy explanation is
suppressed (so the customer doesn't see two conflicting messages).

**Danish translations.** All split-checkout strings now have Danish
translations in `languages/okoskabet-woocommerce-plugin-da_DK.po`/`.mo`.

**Clarification on detection logic.** When a cart contains, say, milk
(only Mondays) and bread (any day), the algorithm correctly finds the
intersection (Mondays) and treats the cart as a SINGLE delivery group
— no split is suggested. Splits are only triggered when there is no
single date that satisfies every item's rules. This was already the
behaviour in 1.3.0; the changelog entry documents it explicitly because
testing revealed it was easy to misread the algorithm.

## 1.3.0 - 2026-05-07

= Split checkout (MVP) =

When a cart contains products whose delivery rules are mutually
incompatible (no single date works for all items), the customer is now
guided through N sequential orders — one per delivery date.

**How it works (customer perspective):**

1. On the checkout page, if a split is required, a red banner appears
   above the form listing the delivery groups with suggested dates.
2. The standard "Place order" button is disabled while the banner is
   open. The customer must tick an acknowledgment checkbox.
3. Clicking "Continue with delivery 1 of N" reduces the cart to
   only the items for delivery 1 and reloads the checkout. A green
   "you're ordering delivery 1 of N" banner takes the red one's place.
4. Customer completes a normal checkout for delivery 1 → pays → sees the
   thank-you page.
5. The thank-you page shows a yellow banner: "You have N-1 more
   deliveries to book — Book next delivery now". Clicking it restores
   the next group's items and redirects back to checkout.
6. Repeat until all groups are completed. The final thank-you page
   shows a green "All deliveries booked!" message.

**How it works (backend perspective):**

- Each split order is fully independent — no parent/child link, no
  payment coordination, no completion rollup.
- Each order is tagged with three post_meta values:
  - `_oko_split_token` — random hex string shared across orders in the
    same split (so an admin can find sibling orders by querying)
  - `_oko_split_step` — 1-based position of this order in the split
  - `_oko_split_total_steps` — total steps for the split
- The split state lives entirely in the WooCommerce session under the
  key `oko_split_state`. No new DB tables.
- Detection reuses `Delivery_Exceptions::collect_applicable_rules` and
  `Delivery_Exceptions::date_passes_rule` — no duplication of business
  logic.

**Out of scope for this MVP (see ROADMAP.md):**

- Email reminder if the customer abandons mid-flow
- Admin order-list UI showing split-membership
- Custom emails referencing the split
- Stock-rollback if step N fails after step N-1 succeeded
- Settings toggle to disable the feature (currently always-on)

## 1.2.18 - 2026-05-07

= Technical debt + performance =

Closes the two remaining items from the 1.2.16 code review (#6 and #8) and
adds two performance fixes for the checkout filter.

**#6 — One-shot upgrade routine for legacy `label_created` event name.**
Before 1.2.7 the plugin stored "label_created" in `_capture_events` and
`_webhook_events` settings; from 1.2.7 onwards the same event is called
"in_shed". Until now `OkoRest::handle_webhook` had to remap the legacy key
on every webhook call. A new `Integrations\Upgrades` class runs a single
migration on `admin_init` that rewrites stored settings once and records
completion in `okoskabet_completed_migrations`. The runtime remap is kept as
a defense-in-depth measure but no longer fires for any site that has loaded
the admin since 1.2.18.

**#8 — Refactor inline checkout JS to enqueued external file.**
The 300+ lines of inline JavaScript that lived in `functions/functions.php`
(delivery-exceptions overlay + delivery-location dropdown UI) have moved
into a new file `assets/build/checkout-helpers.js`. The file is enqueued
via `wp_register_script` / `wp_enqueue_script` so it is cacheable by
browsers and CDNs. PHP-controlled configuration and translatable strings
are passed via two `window` globals injected with `wp_add_inline_script`.

**Performance — per-request cache for `collect_applicable_rules`.**
During a single checkout render Svelte triggers many re-renders, which
previously caused the exceptions filter to re-query category and tag terms
for every product on every call. The result is now memoised per cart-shape
within a single PHP request.

**Performance — deduplicated exception filter logging.**
The same checkout render that triggered repeated rule collection also
emitted 30+ identical "Økoskabet exceptions: ..." lines into `debug.log`
within a few seconds. The log line is now de-duplicated per unique cart
shape per request, leaving the log readable.

## 1.2.17 - 2026-05-07

= Hotfix for 1.2.16 =

Fixes a fatal PHP parse error introduced in 1.2.16 that crashed the plugin's settings page.

The 1.2.16 build inadvertently shipped an orphan code fragment in `backend/views/settings.php` (lines 216-220) — leftover from an earlier cleanup that removed the opening of an `add_field()` call but didn't remove the body. PHP failed with `syntax error, unexpected token "=>"` whenever an admin tried to open the plugin's settings page.

No other changes vs 1.2.16. All 1.2.16 fixes (Payment_Capture in classmap, order-status gate on capture, i18n, JSON_HEX_TAG, sanitization, etc.) are retained.

## 1.2.16 - 2026-05-07

= Critical fixes from external code review =

This release addresses findings from a code review of the 1.2.2 → 1.2.15 changeset.

= Blocker: Payment_Capture missing from autoloader =

The Payment_Capture class — added back in 1.2.2 — was never registered in the optimised Composer classmap. As a result, every webhook attempting payment capture would hit a fatal class-not-found error in production. Both `vendor/composer/autoload_classmap.php` and `vendor/composer/autoload_static.php` are now updated.

= Bug: Capture protected against terminal order statuses =

`Payment_Capture::capture()` now refuses to capture orders that are already cancelled, refunded, or in another non-capturable state. Previously, a late webhook from Økoskabet could re-flip a cancelled order to "processing". The capturable status list defaults to `pending`, `on-hold`, `failed` and is filterable via `okoskabet_capturable_order_statuses`.

= Bug: Timezone-aware date arithmetic =

All `DateTime` constructions in the Delivery Exceptions module now use the WordPress site timezone (via `wp_timezone()`) rather than the server's PHP default. This eliminates a class of off-by-one-day bugs that could appear when the server's timezone (typically UTC) differs from the store's configured timezone (Europe/Copenhagen).

= Bug: Cache key for delivery location options =

The transient holding delivery location options now includes the API environment (production vs staging) and the site locale in its key. Previously, toggling the staging flag would serve stale options for up to 10 minutes.

= i18n regression repaired =

Plugin source strings have been reverted to English, with all Danish text moved into a `da_DK.po`/`.mo` translation file under `languages/`. The previous changes had hard-coded Danish into `__()` calls, which broke display in non-Danish locales and prevented standard translation workflows. Four `__()` calls in `functions.php` were also using the wrong text domain (`'woocommerce'`) — corrected to `O_TEXTDOMAIN`.

* Plugin display in any locale now respects the active language
* Translation can be extended via standard WordPress workflows (`.pot` template included)
* The Danish strings users see today are unchanged — they're just delivered through the proper translation pipeline now

= Security: JSON injection hardening =

The inline JSON payload injected into checkout (`window._okoskabet_checkout`) is now encoded with `JSON_HEX_TAG | JSON_HEX_AMP` flags. This prevents any future malicious or accidental `</script>` sequence in admin-controlled settings from breaking out of the script tag.

= Security: Webhook secret sanitization =

The `_webhook_secret` CMB2 field now declares `sanitize_text_field` as its sanitization callback and `esc_attr` as its escape callback. Previously the field had neither.

= Security & privacy: Webhook diagnostic logging =

The webhook diagnostic logger no longer dumps raw request bodies to `debug.log`. It now logs only a summary (body length, signature presence, event name, shipment reference) and emits even that only when `WP_DEBUG` is enabled. Sensitive headers (`x-hmac-sha256`, `authorization`) are redacted in the dump.

= Code quality =

* All informational `error_log()` calls in `OkoRest`, `Delivery_Exceptions` and `Payment_Capture` are now gated behind `WP_DEBUG`. Exception-path error logging in payment capture remains unconditional (since those represent genuine failures worth recording).
* Filter log line in `Delivery_Exceptions::filter_dates_for_cart` rewritten to be human-readable.
* Customer-facing strings in the explanation overlay JS are now injected from PHP (so they translate via the standard pipeline) instead of being hard-coded.

= Known remaining technical debt =

These were identified in the review and are tracked in `ROADMAP.md` for future releases:

* Inline JS in `functions/functions.php` should move to a properly enqueued file
* The legacy `label_created` event mapping should become a one-shot upgrade routine instead of being applied on every webhook
* No automated test suite yet
* Svelte bundle is hand-patched; needs build pipeline restored

## 1.2.15 - 2026-05-06

= Bedre fejlbesked når kurven har modstridende leveringsregler =

Tidligere viste plugin'et bare "Ingen tilgængelige datoer." når kurven indeholdt produkter med modstridende leveringsregler (fx en frostvare der kun leveres mandage og en almindelig vare der ikke har en mandag indenfor standardvinduet). Det var kryptisk for kunden — de havde ingen idé om hvilket produkt der var problemet eller hvad de skulle gøre.

Nu vises en forklaring der lister hvert problematisk produkt og fortæller hvilken regel der gælder for det:

> **Varerne i din kurv har modstridende leveringsregler så ingen dato passer til dem alle. Se nedenfor.**
> 
> * **bulderbasse** — kan kun leveres mandage
> * **(ingen titel)** — kan tidligst leveres fra den 15. maj 2026
> 
> *Du kan fjerne en eller flere af de markerede varer fra kurven for at få flere leveringsmuligheder, eller kontakte os for hjælp.*

Beskeden har samme funktionalitet for både hjemmelevering og skabsafhentning.

= Teknisk =

* Backend genererer en `exceptions_explanation`-blok med per-produkt forklaringer
* Frontend bruger en MutationObserver-overlay til at indsætte forklaringen i DOM uden at røre den kompilerede Svelte-bundle (mere robust end at patch'e minified kode)
* Forklaringen er på dansk og bruger naturlige formuleringer for ugedage og datoer
* Datoer formateres som "den 15. maj 2026" og ugedage som "mandage", "tirsdage og torsdage" osv

= Fremtid =

På sigt erstattes denne mellemstation af en ægte split-checkout-løsning hvor ordren automatisk kan splittes i flere leveringsdage. Indtil da hjælper denne forklaring i det mindste kunden med at forstå hvad der er galt.

## 1.2.14 - 2026-05-06

= Arkitektur-fix: Leveringsundtagelser virker uden afhængighed af cart-session =

I 1.2.13 forsøgte pluginnet at læse kurvens varer via `WC()->cart->get_cart()` i REST-context, men WooCommerce indlæser ikke session/cart automatisk for REST-kald, og frontend sendte heller ikke session-cookies med. Resultatet var at filteret altid så en tom kurv og sprang filtrering over.

Fixet er at sende kurvens produkt-IDs som query parameter direkte fra frontend:

* Plugin udskriver nu et skjult input `<input id="okoskabet-cart-product-ids">` på checkout, der indeholder en komma-separeret liste af produkt-IDs i kurven
* Svelte-frontend læser feltet og tilføjer `product_ids` som query parameter til både `/wp-json/wp/v2/okoskabet/home_delivery` og `/wp-json/wp/v2/okoskabet/sheds`
* REST-endpoints sender produkt-IDs videre til filteret som anden parameter
* Filteret er ikke længere afhængigt af WC-session-state — det fungerer på samme produkt-IDs uanset hvilken context kaldet kommer fra

Frontend sender også `credentials: 'same-origin'` så session-cookies inkluderes hvis nogen senere får brug for at læse dem.

= Nyt: Undtagelser kan udvide visningsvinduet =

Tidligere kunne undtagelser kun begrænse leveringsdage indenfor "Standard visningsvindue" (tidligere "Maximum dage frem"). Nu udvider `only_on` og `from_until` undtagelser automatisk visningen, så fx en juleudbringning den 24. december er synlig allerede i november — selvom standardvinduet kun viser 3 dage frem.

* Pluginnet beder Økoskabets API om et tilstrækkeligt bredt vindue (op til 365 dage) hvis der er undtagelses-datoer længere ude
* Datoerne udenfor standardvinduet vises kun hvis kunden har et matchende produkt i kurven
* `weekdays`-undtagelser udvider ikke vinduet (de begrænser kun) — i overensstemmelse med deres natur som "kun på faste dage"

= Mellemstation før split-checkout =

Hvis kunden har både en juleand (kun 24. dec) og en almindelig vare i kurven, vil dropdown'en vise 24. dec som leveringsmulighed, og hele ordren leveres på den dato. På sigt kommer en split-checkout-feature der splitter ordren i to leveringsdage hvis kunden hellere vil have det. Indtil da gælder "alt går samme dag"-modellen.

= Settings ændringer =

* "Maximum days into the future" omdøbt til "Standard visningsvindue (dage)"
* Default sænket fra 21 til 3 dage (mere intuitiv standard-værdi)
* Beskrivelsen forklarer nu at undtagelser kan udvide vinduet udover dette tal

= Frontend bundle =

Compiled bundle (`assets/build/plugin-public.js`) er manuelt patchet for at matche `assets/src/api.ts`. Udviklere bør køre den oprindelige Svelte build pipeline ved næste release for at sikre at source og bundle er i sync.

## 1.2.13 - 2026-05-06

= Fix: Leveringsundtagelser virker nu i checkout =

Selvom UI'et virkede og reglerne blev gemt korrekt i 1.2.12, blev de aldrig håndhævet i checkout: alle datoer blev returneret uændret. Årsagen var at WooCommerce ikke automatisk indlæser cart, customer og session for REST API-kald — kun for almindelige page-views. Pluginnets filtreringskode tjekker hvad der ligger i kurven for at afgøre hvilke regler der gælder, og når kurven opfattes som tom, springer filtreringen helt over.

Pluginnet indlæser nu manuelt WooCommerce's frontend-stack i REST-context (via `wc_load_cart()`) før det forsøger at læse kurven. Resultat: leveringsundtagelser begrænser nu de viste datoer korrekt på checkout.

= Debug-logging tilføjet =

Filteret skriver nu en linje til `wp-content/debug.log` hver gang det kører, der viser hvor mange datoer der kom ind, hvor mange der blev tilbage efter filtrering, og hvilke regler der blev anvendt. Brugbart hvis nogle datoer mangler eller dukker op uventet.

## 1.2.12 - 2026-05-06

= Fix: Leveringsundtagelser dukker faktisk op nu =

I 1.2.10 og 1.2.11 var Leveringsundtagelser-funktionaliteten bygget korrekt, men admin-UI'et blev aldrig vist fordi pluginnet bruger en statisk Composer classmap til at finde sine egne klasser, og den nye `Delivery_Exceptions`-klasse manglede i den liste.

Classmap-filerne (`vendor/composer/autoload_classmap.php` og `vendor/composer/autoload_static.php`) er nu opdateret manuelt så pluginnet finder den nye klasse. Hvis fremtidige klasser tilføjes manuelt skal de samme to filer opdateres — eller `composer dumpautoload -o` skal køres i pluginets root-mappe.

Som sidegevinst forklarer dette også hvorfor leveringsregler-systemet i 1.2.9 (kategori-niveau regler) heller aldrig virkede — den klasse manglede sandsynligvis også i classmap.

## 1.2.11 - 2026-05-06

= Fix: Leveringsundtagelser flyttet til hovedsiden =

I 1.2.10 forsøgte pluginnet at registrere "Leveringsundtagelser" som et separat undermenupunkt under plugin-menuen. Det virkede ikke pålideligt fordi timing af `admin_menu`-hooks gjorde at submenuen aldrig blev tilføjet i nogle WordPress-konfigurationer.

I stedet renderes hele undtagelses-administrationen nu direkte på den eksisterende plugin-settings-side, lige under "Export/Import"-sektionen. Du finder den under WP-admin → Økoskabet WooCommerce Plugin (alle indstillinger på samme side).

Funktionaliteten er den samme som 1.2.10 — kun placeringen er ændret.

## 1.2.10 - 2026-05-06

= Nyt: Centraliseret leveringsundtagelser-system =

Erstatter det gamle kategori/produkt-niveau regelsystem fra 1.2.9 med en samlet administrationsside hvor undtagelser oprettes ét sted og knyttes til de kategorier og tags de skal gælde for.

**Ny menupunkt:** WP-admin → Økoskabet WooCommerce Plugin → Leveringsundtagelser

= Tre slags undtagelser =

Hver familie har en master til/fra-knap øverst og kan slås helt fra:

* **Levering kun på faste ugedage** — én konfiguration pr ugedag (Mandag, Tirsdag, ...). Du tilknytter de kategorier og tags der KUN må leveres på den dag. Hvis et produkt matcher flere ugedage, må det leveres på alle de matchende dage
* **Levering kun på en bestemt dag** — opret flere navngivne undtagelser, hver med en specifik dato (fx "Juleudbringning" på 24. december). Hver undtagelse kan slås individuelt aktiv/inaktiv
* **Levering fra (og evt. indtil) en bestemt dag** — opret flere navngivne undtagelser med startdato og valgfri slutdato. Brugbart fx til sæsonprodukter eller kampagner med begrænset leveringsperiode

= Hvordan reglerne kombineres =

Når en kunde har varer i kurven samles ALLE undtagelser der matcher mindst ét produkt. En leveringsdato vises kun hvis ALLE matchende regler tillader den. Eksempel: et produkt matcher både "kun mandage" og "fra 15. maj" — kunden kan da kun vælge mandage på/efter 15. maj.

= Til/fra på individuel undtagelse =

Hver "kun på en bestemt dag"- og "fra/indtil"-undtagelse har sin egen aktiv-checkbox så du midlertidigt kan deaktivere fx en juleundtagelse uden at slette konfigurationen.

= Breaking change =

Det gamle system fra 1.2.9 (regler direkte på kategori, tag og produkt-niveau) er fjernet helt. Hvis du nåede at oprette regler i 1.2.9 vil de IKKE blive automatisk migreret — du skal sætte dem op i det nye Leveringsundtagelser-system. Den gamle data ligger stadig i wp_termmeta og wp_postmeta, men bruges ikke længere af pluginnet.

## 1.2.9 - 2026-05-06

= Leveringsdato-regler nu fuldt funktionelle =

Pluginnet havde indbygget logik for "Leveringsdato-regler" på kategori og produkt, men reglerne blev aldrig faktisk håndhævet i checkout — frontend kaldte ikke filtreringsendpointet. Det er fixet nu: datoer filtreres serverside i de eksisterende endpoints (`get_home_delivery` og `get_sheds`), så frontend automatisk får et renset sæt datoer uden at skulle ændres.

= Nye regel-typer og nye placeringer =

* **Tag-niveau regler** — udover kategori kan du nu sætte leveringsdato-regler på tags (Produkter → Tags → vælg tag → "Økoskabet: Leveringsdato-regel"). Logikken er den samme som kategori
* **"Faste ugedage"-regel** — ny regeltype hvor du kan vælge bestemte ugedage produktet kan leveres på (fx kun mandage og torsdage). Brugbart for friske varer der følger en leveringsplan

= Hvordan reglerne kombineres =

Når en kunde har flere varer i kurven, samles ALLE aktive regler og en dato vises kun hvis ALLE regler tillader det. For et enkelt produkt gælder:

1. Hvis produktet selv har en regel sat, bruges kun den (overskriver alle kategori- og tag-regler)
2. Ellers samles alle regler fra alle produktets kategorier og tags

Så hvis produktet "Æbler" har kategori "Frisk frugt" (regel: kun mandage) og tag "Forudbestilling" (regel: fra 15. maj), kan kunden kun vælge mandage fra 15. maj og frem.

= Nye meta-keys =

* `_okoskabet_date_rule_weekdays` — produktniveau, comma-separeret liste af ugedage (0=søn … 6=lør)
* `okoskabet_date_rule_weekdays` — taxonomy-niveau (samme format)

Eksisterende regler fra 1.2.8 og tidligere virker uændret.

## 1.2.8 - 2026-05-06

= Tre webhook-events i stedet for to =

Pluginnet skelner nu mellem tre forskellige steps i Økoskabets shipment-flow, så betalings-capture og ordre-completion kan udløses præcis hvor det giver mening:

* **Label Printed** — Webshoppen printer labelen og tilføjer en parcel via Økoskabets API. Webhook indeholder en `parcels`-ændring fra tom liste til en ny parcel
* **In Shed** — Økoskabet markerer shipment som "fulfilled" (pakken er lagt i skabet). Webhook indeholder `status: registered → fulfilled`
* **Order Delivered** — Kunden henter pakken. Webhook indeholder `status: fulfilled → delivered`

Settings-siden har nu tre tickboxes for hvert af felterne "Capture-events" og "Completion-events" så administratoren kan vælge præcis hvilket trin der skal trigge hvilken handling.

= Migration =

Eksisterende installationer der havde "Label Created" valgt i settings (fra 1.2.6/1.2.7) vil automatisk blive behandlet som "In Shed" — det er den ægte event det gamle "Label Created" lyttede på. Tjek dine settings og ret eventuelt til "Label Printed" hvis du ønsker capture tidligere i flowet.

## 1.2.7 - 2026-05-06

= Bug fixes =

* **Note-felt og leveringssted gemmes ikke længere samtidigt på samme ordre.** Hvis kunden valgte "Andet" på checkout, skrev en chauffør-besked, og derefter skiftede mening til en almindelig leveringssted-option (fx "Foran hoveddøren"), blev både leveringsstedet og den oprindelige fritekst-besked gemt på ordren. Nu sendes fritekst-beskeden kun videre når "Andet" er valgt; i alle andre tilfælde bruges kun leveringssted-værdien

## 1.2.6 - 2026-05-06

= Webhook fixes =

* **Korrekt HMAC-SHA256 verification af indkomne webhooks.** Pluginnet verificerer nu indkomne webhooks ved at beregne HMAC-SHA256 over request body med en webhook-secret som nøgle, og sammenligner med `x-hmac-sha256`-headeren. Den tidligere implementation tjekkede en API-key i Authorization-headeren — det matchede ikke hvordan Økoskabets backoffice faktisk signerer webhooks
* **Nyt setting "Webhook Secret"** under Webhook & Betaling. Indtast den secret-nøgle der står ud for din webhook-URL i Økoskabets backoffice
* **Korrekt event-mapping.** Pluginnet forventede event-navne som `label_created` og `order_delivered`, men Økoskabet sender `reservation_updated` med en `changes.status.value`-property. Pluginnet oversætter nu automatisk: `fulfilled` status → "Label Created", `delivered` status → "Order Delivered". Eksisterende settings-checkboxe virker uændret
* **Detaljeret logging** af indkomne webhooks (headers, body, parsed params, mapping-resultat) til `wp-content/debug.log` for nemmere fejlfinding

= Breaking change =

* Webhook-funktionalitet kræver nu at "Webhook Secret" er sat. Hvis det er tomt afvises alle indkomne webhooks med fejlbesked i debug.log

## 1.2.4 - 2026-05-06

= Improvements =

* Beskrivende tekst (tidligere "Label: Fritekstfelt") vises nu over Leveringsinfo-dropdownen i stedet for under, så kunden læser den før de vælger leveringssted
* Dropdown-valget for leveringssted (f.eks. "I garagen", "Foran hoveddøren") sendes nu til Økoskabets API som note, så det vises i backoffice's Notes-kolonne
* Fritekstfeltet vises kun ved valg af "Andet" eller når dropdown er slået fra (rettet uventet adfærd fra 1.2.3)

## 1.2.3 - 2026-05-06

= Improvements =

* Leveringsinfo-fritekstfeltet er nu altid synligt ved hjemmelevering, så kunden kan tilføje en besked uanset hvilket leveringssted der er valgt i dropdown'en
* Nyt setting "Skjul WooCommerce ordrenote" — skjuler WooCommerce's standard "Tilføj ordrenote"-felt på checkout, så kunden kun har ét sted at skrive leveringsbesked

## 1.2.2 - 2026-03-05

= Housekeeping =

* Removed unused boilerplate AJAX endpoints that were publicly accessible
* Removed unused boilerplate WP-CLI command
* Removed demo metabox that was registered on a non-existent post type
* Removed unused enqueue stubs and a boilerplate second settings tab
* Cleaned up commented-out demo code from the settings page

## 1.2.1 - 2026-03-05

= Bug Fixes =

* Fixed a fatal error (TypeError) caused by an unused boilerplate cron task on PHP 8.1+

## 1.2.0 - 2026-03-03

= Important =

* Minimum PHP version is now 8.1 (previously 7.4, which has been end-of-life since November 2022)

= Security =

* Fixed an issue where the API key was exposed in REST API responses to the browser
* Fixed a potential cross-site scripting (XSS) issue in the checkout page

= Performance =

* Replaced all direct cURL calls with the WordPress HTTP API for better reliability and error handling
* Fixed a critical issue where API calls to Økoskabet had no timeout, which could cause the site to hang if the API was unresponsive
* Improved plugin startup performance by caching request context detection
* Added proper version numbers to checkout scripts and styles for correct cache busting

= Compatibility =

* Added support for WooCommerce High-Performance Order Storage (HPOS)
* Fixed PHP 8.2 deprecation warnings for dynamic class properties on shipping methods
* REST API endpoints now return proper response objects instead of raw arrays
* Fixed the PHP version check so that the minimum version itself is correctly accepted

= Bug Fixes =

* Fixed order customer note not being saved correctly in some cases
* Fixed special characters in addresses not being properly encoded in API requests
* Fixed a style handle name collision between Mapbox JS and CSS assets
* Settings are now loaded consistently through the filterable helper function

## 1.1.42

* Previous release
