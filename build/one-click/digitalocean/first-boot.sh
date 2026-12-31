#!/bin/bash
# cloud-init runs this once for each Droplet made from the image.
exec /opt/prosper202-setup/setup.sh site >> /var/log/prosper202-setup.log 2>&1
