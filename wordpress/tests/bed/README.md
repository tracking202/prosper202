# Test bed: a throwaway WooCommerce store

`store.sh` stands up a real WordPress and WooCommerce store in containers, in about ten seconds once
the images and zips are cached. It needs Docker, `curl`, `unzip` and `flock`.

```bash
export P202_BED_DIR=/some/scratch/dir
./store.sh up demo --port 8101 --plugins "pixelyoursite ../../prosper202-order-attribution"
./store.sh wp demo -- wc shop_order list --user=admin
./store.sh down demo
```

- `--php 7.4`, `--db mysql:8.0`, `--wp 7.1`, `--wc 11.0.0`, `--hpos no`, `--memory 64M` (WordPress cannot raise it) and `--no-cron` change the host.
- `object-cache.sh demo` gives a running store a Redis object cache; `object-cache.sh demo apart` leaves the command line without it, as on hosts whose cron has no Redis extension. There four tests of `CaptureHttpTest` and `orders-before.js` fail: they change settings or switch the plugin off by the command line, which the pages do not hear of.
- `--plugins` takes directories, zips or WordPress.org slugs.
- Products: `/product/blue-mug/` 19.99, `/product/oak-shelf/` 149.00, `/product/tea-tin/` 7.35. Tax 8.25%
  on goods and shipping, flat-rate shipping 5.99.
- `/checkout/` is the block checkout, `/classic-checkout/` the shortcode one.
- Payments: cash on delivery, bank transfer, and **Pay off-site**, which sends the buyer to another host
  (`127.0.0.1` instead of `localhost`, so cookies do not follow). `#bed-pay-return` pays and returns;
  `#bed-pay-close` pays and never returns, as a closed PayPal tab does.
- The store can reach only itself and its database: `store.sh` blocks everything else in the network and checks it (needs root, `nsenter` and `iptables`). It sends no mail. Sign in with `admin` / `admin`.
