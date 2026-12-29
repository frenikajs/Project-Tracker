#!/bin/sh
# Gets the Dropbox refresh token the Project Tracker needs (docs/dropbox-images.md).
# The Mac version of dropbox-refresh-token.ps1. Run it once, on your own computer:
#   sh docs/dropbox-refresh-token.sh
# It asks for the app key and secret, opens Dropbox in your browser for you to
# click Allow, asks for the code Dropbox shows, and prints the three lines to
# put in config/integrations.php on the live server. Nothing is saved anywhere.

SCOPES='files.content.write files.content.read files.metadata.read sharing.read'

printf '\nDropbox setup for the Project Tracker\n'
printf 'First, on the app'"'"'s Permissions tab, tick these four and press Submit:\n'
for s in $SCOPES; do printf '  %s\n' "$s"; done
printf 'Then copy the key and secret from its Settings tab: https://www.dropbox.com/developers/apps\n\n'

printf 'App key: ';    read -r KEY
printf 'App secret (not shown as you type): '
stty -echo 2>/dev/null; read -r SECRET; stty echo 2>/dev/null; printf '\n'
KEY=$(printf %s "$KEY" | tr -d '[:space:]'); SECRET=$(printf %s "$SECRET" | tr -d '[:space:]')
if [ -z "$KEY" ] || [ -z "$SECRET" ]; then echo 'Both the app key and the app secret are needed.'; exit 1; fi

printf '\nOpening Dropbox in your browser. Click Allow, then copy the code it shows.\n\n'
open "https://www.dropbox.com/oauth2/authorize?client_id=$KEY&response_type=code&token_access_type=offline&scope=$(printf %s "$SCOPES" | sed 's/ /%20/g')"
printf 'Paste the code here: '; read -r CODE
CODE=$(printf %s "$CODE" | tr -d '[:space:]')
if [ -z "$CODE" ]; then echo 'No code was pasted.'; exit 1; fi

# The values go in through stdin, so the secret never shows in the process list.
ANSWER=$(printf 'data-urlencode = "code=%s"\ndata-urlencode = "grant_type=authorization_code"\ndata-urlencode = "client_id=%s"\ndata-urlencode = "client_secret=%s"\n' "$CODE" "$KEY" "$SECRET" \
  | curl -sS -K - https://api.dropboxapi.com/oauth2/token)
REFRESH=$(printf %s "$ANSWER" | sed -n 's/.*"refresh_token"[^"]*"\([^"]*\)".*/\1/p')
if [ -z "$REFRESH" ]; then
  printf '\nDropbox said no:\n%s\n' "$ANSWER"
  echo 'A code works once and only for a few minutes. Run this again to get a fresh one.'
  echo 'If it names a scope, that box is not ticked (and submitted) on the Permissions tab yet.'
  exit 1
fi

printf '\nDone. Put these three lines in config/integrations.php on the live server\n'
printf '(replace the DROPBOX_ lines it already has):\n\n'
printf "define('DROPBOX_APP_KEY',       '%s');\n" "$KEY"
printf "define('DROPBOX_APP_SECRET',    '%s');\n" "$SECRET"
printf "define('DROPBOX_REFRESH_TOKEN', '%s');\n\n" "$REFRESH"
echo 'Keep them private: together they can read and write your whole Dropbox.'
