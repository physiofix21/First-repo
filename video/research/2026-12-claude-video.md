# Как хората правят рийлс с Claude (проучване, декември 2026)

**Колко да му вярваме.** Reddit не допуска Claude, затова липсва. Hacker News, X и блоговете са четени като извадки от търсачка, не като цели страници. Хранилищата в GitHub са прегледани директно. Повечето „топ 10“ статии са от продавачи и са оставени настрана.

## Изводи
| Извод | Източник | Какво правим |
|---|---|---|
| Без насоки Claude само пуска ffmpeg и гледа няколко кадъра | [HN](https://news.ycombinator.com/item?id=47170174) | процес с задължителен контактен лист |
| ffmpeg за рязане, отделен инструмент за анимация; субтитри през браузър са много по-бавни | [HN](https://news.ycombinator.com/item?id=50368804) | ffmpeg-skill + HyperFrames |
| Видеата си приличат заради заданието и еднаквото движение, не заради инструмента | [X](https://x.com/bohdanmotion/status/2069072253522678207), [Roboto](https://robotostudio.com/blog/hyperframes-slop-fix), [snapcn](https://snapcn.dev/why-ai-motion-graphics-look-the-same) | режисьорски план, свои референции |
| Първият опит рядко стига; един автор брои около 26 подкани на интро | [X](https://x.com/mvanhorn/status/2063624356484501832) | Монтажна маса преди рендер |
| Поуките се записват след всеки рендер | [разказ на автор](https://manotsiris.substack.com/p/the-claude-code-setup-that-edits) | `lessons.md` |
| HyperFrames 121 сек. срещу Remotion 298 сек. в един тест на една машина | [Growthcab](https://www.growthcab.com/hyperframes-vs-remotion) | HyperFrames; той е и безплатен |

## Избрано
- [ffmpeg-skill](https://github.com/kajisho5/ffmpeg-skill): локален, поддържан, проверява резултата си.
- [claude-editing-skills](https://github.com/artemnovitckii/claude-editing-skills): готови подредби, пригодени.
- [Ghost Editor](https://github.com/kurbaitaev/ghost-editor), [Kinocut](https://github.com/KyaniteLabs/kinocut), [Agent Video Toolkit](https://github.com/digitalsamba/agent-video-toolkit).

## Отхвърлено
| Какво | Защо |
|---|---|
| Remotion | платен лиценз за организация над 3 души |
| video-use | праща звука към ElevenLabs |
| [herk-edit-kit](https://github.com/nateherkai/herk-edit-kit) | платени услуги; отворен сигнал, че скрипт качва произволен файл |
| [video-editing-skill](https://github.com/social-media-skills/video-editing-skill) | върши същото като ffmpeg-skill |
| openmotion | много отворени грешки |
| [DaVinci Resolve MCP](https://github.com/samuelgursky/davinci-resolve-mcp) | иска програмата на твоя компютър, не в облака |
| CapCut | няма официална връзка; има само неофициални |

Каталог за бъдещо търсене: [awesome-claude-video-skills](https://github.com/zhuyansen/awesome-claude-video-skills).

**Кога да се обнови:** ако инструмент спре да работи, смени лиценза си или потребителят поиска. Иначе не повтаряй проучването.
