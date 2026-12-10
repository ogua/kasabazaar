1. Create a separate SSH key for GitHub to use. I'd rather not reuse your personal id_rsa. Run this in PowerShell and press Enter at the passphrase prompt to leave it empty:

ssh-keygen -t ed25519 -C "github-deploy" -f $HOME\.ssh\kasarose_deploy

*Your identification has been saved in C:\Users\ahmedAhiaFeehi\.ssh\kasarose_deploy
*Your public key has been saved in C:\Users\ahmedAhiaFeehi\.ssh\kasarose_deploy.pub
*The key fingerprint is:
SHA256:kjei7W6devT0X6KMt5xLtkRMgZS/D4/nJ2Ky7hvfCXk github-deploy

##cat ~/.ssh/kasarose_deploy.pub
ssh -o BatchMode=yes -o ConnectTimeout=10 -p 65002 u681407738@46.202.199.203 "echo ok"

2.  Allow that key on the server. Either paste the contents of kasarose_deploy.pub into hPanel → Advanced → SSH Access → SSH Keys, or run this from PowerShell:

type $HOME\.ssh\kasarose_deploy.pub | ssh -p 65002 u681407738@46.202.199.203 "cat >> ~/.ssh/authorized_keys"

3. Add the repository secrets. Go to GitHub → ogua/kasabazaar → Settings → Secrets and variables → Actions → New repository secret:

Secret	Value
SSH_HOST	46.202.199.203
SSH_PORT	65002
SSH_USER	u681407738
SSH_PRIVATE_KEY	the whole contents of kasarose_deploy (the private file, without .pub)
SSH_PASSPHRASE	leave it out if the key has no passphrase

For SSH_PRIVATE_KEY, run this in PowerShell to copy the private key to your clipboard:
Get-Content $HOME\.ssh\kasarose_deploy -Raw | Set-Clipboard

The server already pulls from GitHub without asking you for anything, so it can keep using whatever access it has now.

4. Commit and push the workflow file. That push will trigger the first deploy.