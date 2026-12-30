# Lista dokumentów PDF i powiadomienia — 1.5.1

## Instalacja
1. W WordPress przejdź do **Wtyczki → Dodaj nową → Wyślij wtyczkę na serwer**.
2. Wybierz archiwum ZIP i aktywuj wtyczkę (lub zaktualizuj istniejącą instalację).
3. W panelu pojawi się menu **Listy PDF**.
4. Utwórz listę, dodaj separatory sekcji, a następnie przypisz dokumenty PDF do odpowiednich sekcji.
5. Wstaw shortcode, np. `[pdf_list id="1"]`, na wybranej stronie.

## Sekcje listy
W panelu danej listy dodaj separator, podając jego tytuł (np. „Regulaminy”, „Uchwały”, „Pozostałe dokumenty”). Przy dodawaniu lub edycji PDF wybierz sekcję, do której ma należeć dokument. Na stronie każda sekcja jest wyświetlana jako osobny nagłówek i tabela. Dokumenty bez przypisanej sekcji są wyświetlane osobno.

Jedna instancja shortcode ma jedną wyszukiwarkę AJAX. Wyszukiwanie przeszukuje wszystkie sekcje tej listy, a wyniki pozostają pogrupowane pod właściwymi nagłówkami.

## Subskrypcje i powiadomienia
Subskrypcja jest globalna dla całej witryny, a nie dla pojedynczej listy ani sekcji. Adres e-mail jest przechowywany tylko raz i po potwierdzeniu otrzymuje powiadomienia o dodaniu dokumentu lub wykrytej zmianie pliku PDF na dowolnej liście. Formularz może być wyświetlany przy różnych listach — zapis z dowolnego z nich daje ten sam globalny zakres powiadomień.

Przy aktualizacji z wcześniejszej wersji wtyczka przenosi dotychczasowe subskrypcje do wspólnej grupy. Jeśli ten sam adres był zapisany na kilku listach, zachowywany jest jeden rekord, preferując potwierdzoną subskrypcję. Panel subskrybentów pokazuje teraz globalną listę adresów oraz historię zdarzeń ze wszystkich list.

## Ważne
Przed aktualizacją wykonaj kopię zapasową bazy danych i plików. Po instalacji przetestuj sekcje, wyszukiwanie, potwierdzanie/rezygnację z subskrypcji i dostarczanie e-maili na kopii strony. SMTP należy skonfigurować osobno w WordPress.


## Nowości w wersji 1.5.1
- Edycja głównej nazwy listy bez zmiany identyfikatora shortcode.
- Edycja nazw separatorów/sekcji bez zmiany przypisania dokumentów.
- Sortowanie dokumentów po dacie dodania, dacie aktualizacji, nazwie, numerze dokumentu, dacie dokumentu i sekcji (rosnąco lub malejąco).
- Globalne wyszukiwanie AJAX w panelu administracyjnym po tytule, numerze, opisie i nazwie listy. Wynik pozwala przejść bezpośrednio do edycji lub podglądu PDF.
- Podgląd szablonu e-mail z podstawionymi przykładowymi wartościami oraz możliwość wysłania testu na wskazany adres. Zapisany temat i treść są wykorzystywane do rzeczywistych powiadomień.
