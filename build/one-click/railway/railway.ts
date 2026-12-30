// Prosper202 on Railway: `.railway/railway.ts` of a project, then
// `railway config plan` and `railway config apply`. The claim link is in the
// prosper202 service's log.
import { defineRailway, image, project, service, volume } from "railway/iac";

export default defineRailway(() => {
  const mysqlData = volume("mysql-data");
  const state = volume("prosper202-state");

  const db = service("mysql", {
    source: image("mysql:8.0"),
    start: "docker-entrypoint.sh mysqld --max-connections=400 --skip-log-bin",
    env: {
      MYSQL_DATABASE: "prosper202",
      MYSQL_ROOT_PASSWORD: { generator: "${{secret(48)}}" },
    },
    volumeMounts: { "/var/lib/mysql": mysqlData },
  });

  const cache = service("memcached", { source: image("memcached:1.6-alpine") });

  const web = service("prosper202", {
    source: image("ghcr.io/tracking202/prosper202:@VERSION@"),
    healthcheck: "/health/",
    healthcheckTimeout: 300,
    env: {
      PORT: "80",
      APP_ENV: "production",
      P202_DISABLE_AUTO_UPGRADE: "1",
      P202_ONE_CONTAINER: "1",
      P202_DB_WAIT: "200",
      P202_PUBLIC_ORIGIN: "https://${{RAILWAY_PUBLIC_DOMAIN}}",
      P202_SERVER_STATE_DIR: "/var/lib/prosper202/api-v3-state",
      P202_GEO_DIR: "/var/lib/prosper202/geo",
      P202_EXPORT_DIR: "/var/lib/prosper202/exports",
      P202_TRUSTED_PROXIES: "cloudflare,10.0.0.0/8,100.64.0.0/10,172.16.0.0/12,192.168.0.0/16,fc00::/7",
      MYSQL_DATABASE: "prosper202",
      MYSQL_ROOT_PASSWORD: db.env.MYSQL_ROOT_PASSWORD,
      DB_HOST: db.env.RAILWAY_PRIVATE_DOMAIN,
      MC_HOST: cache.env.RAILWAY_PRIVATE_DOMAIN,
    },
    volumeMounts: { "/var/lib/prosper202": state },
  });

  return project("prosper202", { resources: [mysqlData, state, db, cache, web] });
});
