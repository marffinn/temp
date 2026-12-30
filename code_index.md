# Indeks kodu — Listy dokumentów PDF 1.5.1

## Cel wtyczki
Wtyczka WordPress umożliwia tworzenie nazwanych list PDF, dzielenie każdej listy na zatytułowane sekcje, wyszukiwanie AJAX i globalne powiadomienia e-mail.

## Sekcje i frontend
Każda lista może zawierać dowolną liczbę separatorów/sekcji. Administrator przypisuje dokumenty do sekcji przy dodawaniu lub edycji PDF. Frontend renderuje osobną tabelę pod nagłówkiem każdej sekcji. Jedna instancja `[pdf_list id="123"]` zawiera jedną wyszukiwarkę, która filtruje dokumenty ze wszystkich sekcji tej listy.

## Shortcode
`[pdf_list id="123"]`

## Subskrypcje
Subskrypcje są globalne dla całej witryny (`list_id=0` w tabeli subskrybentów). Każdy potwierdzony adres otrzymuje powiadomienia o zdarzeniach na wszystkich listach PDF. Panel administracyjny pokazuje globalnych subskrybentów i wspólną historię powiadomień. Aktualizacja migruje dotychczasowe rekordy per-list do jednego rekordu na adres e-mail.

## Pliki
- `pdf-document-lists.php` — schemat bazy danych, migracja, panel administracyjny, shortcode, AJAX, subskrypcje i powiadomienia.
- `assets/admin.js` — wybór PDF z Biblioteki mediów.
- `assets/front.js` — wyszukiwarka AJAX i formularz globalnej subskrypcji.
- `assets/front.css` — tabele, nagłówki sekcji i formularz subskrypcji.

## Kontrola przed wdrożeniem
Przed wdrożeniem wykonaj kopię zapasową i przetestuj aktualizację na kopii witryny, w tym migrację subskrybentów, przypisywanie dokumentów do sekcji, wyszukiwanie, potwierdzenie/rezygnację i wysyłkę wiadomości.


## Panel administracyjny 1.5.1
Nazwy list i sekcji można edytować. Tabele dokumentów mają sortowanie po dacie dodania/aktualizacji, nazwie, numerze, dacie dokumentu i sekcji. Globalna wyszukiwarka AJAX zwraca skróty do edycji oraz podglądu pliku. Ustawienia e-mail zawierają podgląd renderowanego szablonu i testową wysyłkę na wskazany adres.
