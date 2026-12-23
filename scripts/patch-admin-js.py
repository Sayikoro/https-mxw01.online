#!/usr/bin/env python3
"""Замена живого JS-блока дашборда (опрос ?api=stats) на минимальный скрипт
(только индикатор силы пароля) + удаление #upd из футера. admin v1.0.68."""
import re

P = "/home/z/my-project/scripts/php-admin/index.php"
src = open(P, encoding="utf-8").read()

start = src.index("  <script>\n  /* - живой дашборд: опрос ?api=stats")
end = src.index("  })();\n  </script>", start) + len("  })();\n  </script>")

new_js = '''  <script>
  /* - вся статистика дашборда рендерится СЕРВЕРОМ (срез на момент загрузки,
     «раз в день собирается и копится», живого опроса больше нет) —
     JS остался только для индикатора силы пароля на формах - */
  (function () {
    "use strict";
    document.querySelectorAll(".pw").forEach(function (inp) {
      inp.addEventListener("input", function () {
        var v = inp.value, s = 0;
        if (v.length >= 8) s++;
        if (v.length >= 12) s++;
        if (/[а-яa-z]/.test(v) && /[А-ЯA-Z]/.test(v)) s++;
        if (/\\d/.test(v)) s++;
        if (/[^\\wа-я]/.test(v)) s++;
        var meter = inp.parentElement.querySelector(".meter i");
        if (!meter) return;
        meter.style.width = (s * 20) + "%";
        meter.style.background = s <= 2 ? "var(--err)" : s === 3 ? "var(--amber)" : "var(--ok)";
      });
    });
  })();
  </script>'''

src = src[:start] + new_js + src[end:]

# футер: #upd («обновлено …») больше не нужен
src = src.replace('    <span class="spacer"></span>\n    <span id="upd" class="muted"></span>\n  </footer>',
                  '    <span class="spacer"></span>\n  </footer>')

open(P, "w", encoding="utf-8").write(src)
print("OK: JS заменён, длина файла", len(src))
