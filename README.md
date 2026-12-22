# RcAiDiscovery

Shopware-6-Erweiterung, die einen Shop für KI-Suchen auffindbar macht: Sie liefert `/llms.txt` und `/llms-full.txt`
aus, prüft die robots.txt auf die bekannten KI-Crawler und setzt auf Wunsch eigene Regeln je Zweck, also für Suche,
Abruf auf Nutzerwunsch und Training getrennt.

![Prüfung der robots.txt: jeder KI-Crawler mit Zustand, gruppiert nach Suche, Abruf auf Nutzerwunsch und Training](docs/images/robots-check.png)

## Funktionen

| Bereich | Umfang |
|---|---|
| llms.txt | Kurz- und Langfassung je Verkaufskanal-Domain, aus den Shop-Daten erzeugt, täglich aktualisiert |
| Pflege | Titel, Kurzbeschreibung und eigener Abschnitt in den Einstellungen; einzelne Dateien von Hand bearbeiten |
| Prüfung | Zustand jedes bekannten KI-Crawlers in der robots.txt, je Verkaufskanal |
| Regeln | Erlauben oder Sperren je Gruppe, Schutzregeln des Shops werden übernommen, eigene Regeln bleiben |
| Wartung | Crawler-Liste an einer Stelle, Prüfung, Regeln und Anzeige ziehen nach |

## Worum geht's?

Immer mehr Leute fragen ChatGPT oder Perplexity, bevor sie ein Produkt kaufen.
Damit ein Shop in diesen Antworten sauber auftaucht, braucht er zwei Dinge: eine **llms.txt**, die den KIs die
wichtigsten Inhalte strukturiert anbietet, und eine **robots.txt**, die die KI-Crawler auch
tatsächlich hereinlässt. RcAiDiscovery kümmert sich um beides.

## Was kann es?

**llms.txt ausliefern**
Das Plugin liefert unter `/llms.txt` eine für KI-Systeme aufbereitete Übersicht des Shops aus,
im offiziellen llms.txt-Format (Markdown). Der Inhalt wird **automatisch aus den Shop-Daten
generiert** (Shopname, Beschreibung, Kernkategorien, wichtige Seiten, Kontakt) und lässt sich
im Admin **überschreiben und ergänzen**. Das gilt je Sales-Channel-Domain.

In der Plugin-Konfiguration stehen dafür drei Felder bereit: **Titel**, **Kurzbeschreibung** und
**zusätzlicher Inhalt** (ein eigener Markdown-Abschnitt, der vor der Sitemap angehängt wird).
Jedes Feld wirkt für sich. Was leer bleibt, kommt weiterhin automatisch aus den Shop-Daten.

Die Dateien werden **gespeichert und täglich aktualisiert**, nicht bei jedem Abruf neu gebaut, und zwar
je Verkaufskanal-Domain eine Kurz- und eine Langfassung. In der Karte „Gespeicherte llms-Dateien“
zeigt der Admin Stand und Zustand jeder Datei und bietet drei Aktionen: *Jetzt aktualisieren*,
*Bearbeiten* und *Neu generieren*. Eine von Hand bearbeitete Datei gilt als redaktionell gepflegt
und wird von der geplanten Aktualisierung nicht überschrieben; *Neu generieren* ist der bewusste
Weg zurück zum automatischen Inhalt.

![Gespeicherte llms-Dateien je Domain mit Stand und Bearbeiten](docs/images/llms-files.png)

**robots.txt auf KI-Crawler prüfen**
Das Plugin prüft, ob die relevanten KI-Crawler durch die robots.txt zugelassen sind, und zeigt den
Status im Admin an: grün oder rot je Crawler, gruppiert nach Zweck.

**KI-Regeln setzen**
Auf Wunsch trägt das Plugin die Regeln selbst in die von Shopware erzeugte robots.txt ein. Die
Entscheidung fällt je Gruppe, weil die Bots unterschiedlichen Wert haben:

| Gruppe | Beispiele | Was sie bringen |
|---|---|---|
| Suche und Zitation | OAI-SearchBot, Claude-SearchBot, PerplexityBot | Sichtbarkeit, der Shop wird in KI-Antworten zitiert und verlinkt |
| Abruf auf Nutzerwunsch | ChatGPT-User, Claude-User, MistralAI-User | direkter Kundenkontakt, oft mit Kaufabsicht |
| Training | GPTBot, ClaudeBot, CCBot | keine Sichtbarkeit, reine Abgabe von Inhalten |

Erlaubende Regeln übernehmen die Schutzregeln des Shops: die Vorgaben des Kerns (etwa keine Parameter-URLs) und die
Sperren, die im Regelfeld für alle Crawler stehen (etwa `/account/` und `/checkout/`).
Eine bereits im Shop gepflegte Regel für einen Crawler bleibt unangetastet. `Bingbot` wird bewusst
nur geprüft und nie geregelt. Er trägt Microsoft Copilot, ist aber zugleich die klassische
Bing-Suche.

![Einstellungen der KI-Regeln: Schalter und eine Auswahl je Gruppe](docs/images/ai-rules.png)

## Voraussetzungen

- Shopware 6.7 (getestet), Constraint `~6.7.0 || ~6.8.0`
- PHP ≥ 8.2

## Installation

```bash
bin/console plugin:refresh
bin/console plugin:install --activate RcAiDiscovery
bin/console cache:clear
```

## Entwicklung

```bash
composer install
composer quality   # cs-check + phpstan + phpunit
```

## Wartung

Die Liste der KI-Crawler veraltet zwangsläufig, neue Anbieter-Tokens erscheinen mehrmals im Jahr. Sie
steht als gepflegte Liste in `src/Service/Robots/AiCrawlerCatalog.php`. Ein neuer Crawler wird dort
mit seiner Gruppe ergänzt, und Prüfung, Regeln und Anzeige ziehen automatisch nach.

Die gespeicherten Dateien aktualisiert eine geplante Aufgabe täglich
(`rc_ai_discovery.llms_generate`). Sie lässt sich jederzeit von Hand auslösen:

```bash
bin/console scheduled-task:run-single rc_ai_discovery.llms_generate
```

## Lizenz

Proprietär (`proprietary` in `composer.json`). Entwickelt von [Ruhrcoder](https://ruhrcoder.de).
