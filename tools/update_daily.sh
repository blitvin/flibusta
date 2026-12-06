#!/bin/sh
. /tools/paths.sh
URL="${FLIBUSTA_URL:-https://flibusta.is}/daily/"
DEST_DIR="$DAILY_LIBRARY_PATH"


echo "update_daily.sh : start running" >&2

exec 199> "$ADMINOPLOCKFILE"
if ! flock -n 199; then
  echo "update_daily.sh : failed to obtain admin op lock" >&2
  exit 1;
fi

echo "Running update_daily.sh"
mkdir -p "$DEST_DIR"
curl -s "$URL" > "${TMP_PATH}page.html"
grep -Eo 'href="f\.(fb2|n)\.[0-9\-]+\.zip"' "${TMP_PATH}page.html" | sed 's/href="//;s/"//' > "${TMP_PATH}links.txt"

while IFS= read -r file; do
#    wget -c -P "$DEST_DIR" "$URL$file"
    /tools/refresh_file.sh $file "${URL}${file}" $DEST_DIR
done < "${TMP_PATH}links.txt"

rm "${TMP_PATH}page.html" "${TMP_PATH}links.txt"
#remove old etag files for local directory 
for fl in `find $CLEARLIST_PATH -name 'update_daily_clearlist*' -mtime +90 -print`
do
 echo "Found old cleanlist $fl" >&2
 while read -r line; do
  if [ "$line" != "" ] ; then
   rm -f "${ETAG_PATH}`basename $line`"
  fi
 done < $fl
 rm -f $fl
done
echo Обновление закончено
echo "update_daily.sh : finished" >&2
date > "${TIMESTAMPS_PATH}update_daily"
exec 199>&-