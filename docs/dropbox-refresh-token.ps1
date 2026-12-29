# Gets the Dropbox refresh token the Project Tracker needs (docs/dropbox-images.md).
# Run it once, on your own computer:
#   powershell.exe -NoProfile -ExecutionPolicy Bypass -File docs\dropbox-refresh-token.ps1
# It asks for the app key and secret, opens Dropbox in your browser for you to
# click Allow, asks for the code Dropbox shows, and prints the three lines to
# put in config/integrations.php on the live server. Nothing is saved anywhere.

Write-Host ''
Write-Host 'Dropbox setup for the Project Tracker' -ForegroundColor Magenta
Write-Host 'Copy these from your app''s Settings tab at https://www.dropbox.com/developers/apps'
Write-Host ''
$key    = (Read-Host 'App key').Trim()
$secret = (Read-Host 'App secret').Trim()
if (-not $key -or -not $secret) { Write-Host 'Both the app key and the app secret are needed.' -ForegroundColor Red; exit 1 }

Write-Host ''
Write-Host 'Opening Dropbox in your browser. Click Allow, then copy the code it shows.'
Start-Process "https://www.dropbox.com/oauth2/authorize?client_id=$key&response_type=code&token_access_type=offline&scope=files.content.write%20files.content.read%20files.metadata.read%20sharing.read"
Write-Host ''
$code = (Read-Host 'Paste the code here').Trim()
if (-not $code) { Write-Host 'No code was pasted.' -ForegroundColor Red; exit 1 }

try {
    $answer = Invoke-RestMethod -Method Post -Uri 'https://api.dropboxapi.com/oauth2/token' -Body @{
        code          = $code
        grant_type    = 'authorization_code'
        client_id     = $key
        client_secret = $secret
    }
} catch {
    Write-Host ''
    Write-Host 'Dropbox said no:' -ForegroundColor Red
    if ($_.ErrorDetails -and $_.ErrorDetails.Message) { Write-Host $_.ErrorDetails.Message } else { Write-Host $_.Exception.Message }
    Write-Host 'A code works once and only for a few minutes. Run this again to get a fresh one.'
    exit 1
}

if (-not $answer.refresh_token) {
    Write-Host 'Dropbox answered without a refresh token. Run this again.' -ForegroundColor Red
    exit 1
}

Write-Host ''
Write-Host 'Done. Add these three lines to the end of config/integrations.php on the live server' -ForegroundColor Green
Write-Host '(if it already has DROPBOX_ lines, replace them):' -ForegroundColor Green
Write-Host ''
Write-Host "define('DROPBOX_APP_KEY',       '$key');"
Write-Host "define('DROPBOX_APP_SECRET',    '$secret');"
Write-Host "define('DROPBOX_REFRESH_TOKEN', '$($answer.refresh_token)');"
Write-Host ''
Write-Host 'Keep them private: together they can read and write your whole Dropbox.'
