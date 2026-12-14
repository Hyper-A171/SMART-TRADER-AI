# Copy this file to ..\deploy.config.ps1 (gitignored) and fill in your Hostinger connection details.
# Choose Mode = 'ssh' (recommended, fastest, clears Laravel caches automatically)
# or Mode = 'ftps' (works on all plans via curl.exe without SSH).

@{
    Mode           = 'ssh' # 'ssh' or 'ftps'

    # --- SSH / SCP Settings (Hostinger hPanel -> Advanced -> SSH Access) ---
    SshHost        = 'YOUR_HOSTINGER_SSH_IP_OR_HOSTNAME'
    SshPort        = 65002
    SshUser        = 'u223765582'
    SshKeyPath     = (Join-Path (Join-Path $env:USERPROFILE '.ssh') 'id_ed25519_smarttrader')
    RemotePath     = '/home/u223765582/domains/techdwar.com/public_html/sta'
    RemotePhpBin   = '/opt/alt/php84/usr/bin/php'

    # --- FTPS Settings (Hostinger hPanel -> Files -> FTP Accounts) ---
    FtpHost        = 'YOUR_HOSTINGER_FTP_HOST'
    FtpPort        = 21
    FtpUser        = 'u223765582.YOUR_FTP_USER'
    FtpPassword    = 'YOUR_FTP_PASSWORD'
    FtpRemoteDir   = '/' # Set '/' if FTP user root is already /domains/techdwar.com/public_html/sta
    FtpUseTls      = $true

    # --- Live Smoke Check URL ---
    HealthCheckUrl = 'https://sta.techdwar.com/login'
}
