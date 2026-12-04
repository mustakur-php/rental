#!/bin/bash
#
# يسحب تنبيهات أخطاء تطبيق الإيجارات ويمرّرها لقناة الخادم (OBS-02).
#
# يُشغَّل من كرون الـ root كل دقيقة. السبب أنه بالـ root لا بالـ www-data:
# التوكن في /etc/smartcore/monitor.conf بصلاحية 600 و sc-notify محجوز
# للـ root، وذلك مقصود — فالتطبيق يكتب في ملفّ يملكه، وهذا يقرؤه ويُرسل.
# فلا يرى www-data التوكن أبداً.
#
# التركيب:
#   install -m 755 sc-drain-rental-alerts.sh /usr/local/sbin/sc-drain-rental
#   وسطر في كرون الـ root:
#   * * * * * /usr/local/sbin/sc-drain-rental >/dev/null 2>>/var/log/smartcore-monitor.log

set -uo pipefail

# المسارات قابلة للتجاوز بالبيئة كي يُختبر هذا السكربت فعلاً: نصف
# التنبيه الذي لا يُختبر هو النصف الذي يسقط صامتاً يوم الحاجة.
APP_STORAGE="${SC_RENTAL_ALERTS:-/var/www/rental/storage/app/alerts}"
SPOOL="$APP_STORAGE/pending.jsonl"
NOTIFY="${SC_NOTIFY:-/usr/local/sbin/sc-notify}"

# حدّ لكل تشغيل: حلقة خطأ قد تُنتج مئات الأسطر في دقيقة، وإغراق القناة
# يُفقدها قيمتها. ما زاد يُلخَّص في سطر واحد.
MAX_PER_RUN=8

[ -s "$SPOOL" ] || exit 0
[ -x "$NOTIFY" ] || { echo "$(date -u '+%F %T UTC') sc-drain: لا ساعي في $NOTIFY" >&2; exit 1; }

# نُزيح الملف قبل القراءة لا بعدها: التطبيق يكتب بـ FILE_APPEND، فلو قرأنا
# ثم حذفنا لفقدنا ما كُتب بين القراءة والحذف. والإزاحة تجعل الكتابة التالية
# تُنشئ ملفاً جديداً، وما كان مفتوحاً يُكمل في الملف المُزاح الذي نقرؤه.
BATCH="$SPOOL.$(date +%s).$$"
mv "$SPOOL" "$BATCH" 2>/dev/null || exit 0

sent=0
total=0

while IFS= read -r line; do
    [ -n "$line" ] || continue
    total=$(( total + 1 ))

    [ "$sent" -lt "$MAX_PER_RUN" ] || continue

    # النصّ يأتي مصوغاً من التطبيق؛ وإن غاب المفتاح نُرسل السطر كما هو
    # كي لا يُكتم تنبيهٌ بسبب خلل في الصياغة.
    text=$(printf '%s' "$line" | jq -r '.text // empty' 2>/dev/null)
    [ -n "$text" ] || text="⚠ تنبيه غير مقروء: $line"

    if "$NOTIFY" "$text"; then
        sent=$(( sent + 1 ))
    fi
done < "$BATCH"

if [ "$total" -gt "$MAX_PER_RUN" ]; then
    "$NOTIFY" "⚠ و$(( total - MAX_PER_RUN )) خطأ آخر في الدقيقة نفسها — انظر storage/logs"
fi

rm -f "$BATCH"
