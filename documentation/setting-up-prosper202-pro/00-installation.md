# Installing Prosper202

## Downloading Prosper202

You can download our latest version here: **https://my.tracking202.com**.

Please note that our software is free to download.

Documentation, tutorials, and what you find here are available for free but beyond that, if you require support of any kind, you'll need to be on a premium paid support plan. You can sign up and view our support plans here:

**https://my.tracking202.com**

## Installing Prosper202

You will need a [web host](../partnering-with-us/01-web-hosting-services.md) in order to install Prosper202. We highly recommend getting at least VPS hosting as some shared hosting services do not work well with Prosper202. If you need recommendations for a web host to install Prosper202, we recommend these hosting companies [here](../partnering-with-us/01-web-hosting-services.md).

Our installer was inspired by the WordPress installer, and we have made it almost exactly the same as theirs. It can generally be installed in about 5 minutes or less by simply uploading the files to a dedicated domain and then running the installer. The following installation guide will help you install Prosper202.

Before you begin the install, there are few things you need to check, have, and do.

## System Requirements

Below is a sample screenshot of what you'll need with your hosting company to install Prosper202:
![Screen Shot 2015-12-16 at 2.40.37 PM.png](../images/installation-1.png)
If you are not using one of our recommended hosts and are unsure if your host supports the above, please ask your hosting company. Every host should be able to host the requirements above, just maybe not by default.

With a terminal on the server, `bin/p202-preflight` checks all of it, the
domain included, and says what to fix; run it as the web server's user (see
"Check a server first" in the README). The installer's first page shows the
same checks.

## Things You Need For The Installation

You need access to your site and its directory and software to proceed with the installation.

These are:

1. An access to your web server (via shell or FTP).
2. A text editor.
3. An FTP Client (if you need to install Prosper202 on a remote server).
4. Your web browser of choice.

Begin your installation by:

1. Checking to ensure that you and your web host has the [minimum requirements](http://prosper.tracking202.com/apps/about/requirements.php) to run Prosper202.
2. Download the latest release of Prosper202.
3. Unzip the downloaded file to a folder on your hard drive.
4. Print this page out if necessary so you have it handy during the installation.

## Where To Install It

1. **Under a path of your own site**, such as `https://www.example.com/t/`. Use this when you can change your site's web server or CDN: cookies and pixels then belong to your own site. [Serving Prosper202 under a path of your own site](../features/path-mode.md) has the nginx, Cloudflare, Fastly and AWS CloudFront configs.
2. **On a domain of its own**, such as `track.example.com`. This is the older setup. It needs no change to your site, but [Safari limits what a separate tracking domain can remember](../features/path-mode.md#what-safari-does-to-a-separate-tracking-domain).

The installer asks which one you are using. Copying Prosper202 into a folder of another site's web root is neither: give it its own directory or server, and send the path to it.

You will need to rename 202-config-sample.php to 202-config.php and create a new database and new database user with your web host. Once you do, enter this information in the 202-config.php file in the correct spot and go to your URL to proceed with finishing installing Prosper202.

You should be able to create a new username and password for your Prosper install and login with that.

## How-To Install Video

**Video:** [Prosper202 Tutorial - How To Install Prosper202 1.8.3](https://www.youtube.com/watch?v=Qbb8k0F3SjA&feature=youtu.be)

**[Click here to proceed to Step 0](01-step-0.md)**
