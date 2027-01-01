# The Droplet 1-Click image. `packer build` makes a snapshot in the account
# DIGITALOCEAN_TOKEN names, which costs money and is the owner's to run.
packer {
  required_plugins {
    digitalocean = {
      version = ">= 1.4.0"
      source  = "github.com/digitalocean/digitalocean"
    }
  }
}

variable "marketplace_partners" {
  type        = string
  description = "A checkout of github.com/digitalocean/marketplace-partners"
}

source "digitalocean" "prosper202" {
  image         = "ubuntu-24-04-x64"
  region        = "nyc3"
  size          = "s-1vcpu-2gb"
  ssh_username  = "root"
  snapshot_name = "prosper202-@VERSION@"
}

build {
  sources = ["source.digitalocean.prosper202"]

  provisioner "shell" {
    inline = ["cloud-init status --wait || true", "mkdir -p /opt/prosper202-setup"]
  }
  provisioner "file" {
    source      = "${path.root}/../server/"
    destination = "/opt/prosper202-setup"
  }
  provisioner "file" {
    source      = "${path.root}/first-boot.sh"
    destination = "/var/lib/cloud/scripts/per-instance/01-prosper202"
  }
  provisioner "file" {
    source      = "${path.root}/motd.sh"
    destination = "/etc/update-motd.d/99-prosper202"
  }
  provisioner "shell" {
    inline = [
      "chmod 0755 /opt/prosper202-setup/setup.sh /var/lib/cloud/scripts/per-instance/01-prosper202 /etc/update-motd.d/99-prosper202",
      "install -m 0755 /opt/prosper202-setup/finish.sh /usr/local/sbin/prosper202-finish",
      "/opt/prosper202-setup/setup.sh packages",
      "/opt/prosper202-setup/setup.sh release @VERSION@ @SHA256@",
      "systemctl stop mariadb nginx",
      "ufw allow OpenSSH && ufw allow 'Nginx Full' && ufw --force enable",
      "DEBIAN_FRONTEND=noninteractive apt-get -y full-upgrade",
    ]
  }
  # DigitalOcean's own cleanup, then its check of the image, which fails the build.
  provisioner "shell" {
    scripts = [
      "${var.marketplace_partners}/scripts/90-cleanup.sh",
      "${var.marketplace_partners}/scripts/99-img-check.sh",
    ]
  }
}
