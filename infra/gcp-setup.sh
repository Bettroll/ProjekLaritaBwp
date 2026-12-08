#!/usr/bin/env bash
# =============================================================================
# Larita Bakery — membangun seluruh infrastruktur GCP (Fase 6 panduan).
#
# Jalankan SEKALI di Cloud Shell dari folder root proyek:
#   git clone -b deploy-gcp https://github.com/Bettroll/ProjekLaritaBwp.git
#   cd ProjekLaritaBwp && bash infra/gcp-setup.sh
#
# Skrip ini tidak idempoten: bila gagal di tengah jalan, perbaiki penyebabnya
# lalu jalankan sisa perintah secara manual mulai dari langkah yang gagal.
# =============================================================================
set -euo pipefail

# ===================== ISI NILAI INI =====================
PROJECT_ID="isi-project-id"
DOMAIN="larita.contoh.my.id"
VERTEX_MODEL="isi-id-model-gemini-flash"   # ID Gemini Flash "latest stable" (Vertex AI → Model versions and lifecycle)
ADMIN_EMAIL="admin@larita.test"            # akun admin pertama
# =========================================================
REGION="asia-southeast2"
MEDIA_BUCKET="${PROJECT_ID}-larita-media"
REPORT_BUCKET="${PROJECT_ID}-larita-reports"
REPO="larita"
IMAGE="${REGION}-docker.pkg.dev/${PROJECT_ID}/${REPO}/app:v1"
RUN_SA="larita-run@${PROJECT_ID}.iam.gserviceaccount.com"
SCHED_SA="larita-scheduler@${PROJECT_ID}.iam.gserviceaccount.com"

if [[ "$PROJECT_ID" == "isi-project-id" ]]; then
  echo "Isi dulu PROJECT_ID, DOMAIN, dan VERTEX_MODEL di bagian atas skrip." >&2
  exit 1
fi

gcloud config set project "$PROJECT_ID"

# ---------- 0. Aktifkan API ----------
gcloud services enable run.googleapis.com sqladmin.googleapis.com redis.googleapis.com \
  compute.googleapis.com servicenetworking.googleapis.com artifactregistry.googleapis.com \
  secretmanager.googleapis.com cloudscheduler.googleapis.com \
  aiplatform.googleapis.com storage.googleapis.com iamcredentials.googleapis.com \
  logging.googleapis.com monitoring.googleapis.com

# ---------- 1. Jaringan: VPC, subnet, Private Service Access, firewall ----------
gcloud compute networks create larita-vpc --subnet-mode=custom
gcloud compute networks subnets create larita-subnet --network=larita-vpc \
  --region="$REGION" --range=10.10.0.0/24 --enable-private-ip-google-access

# Rentang IP privat untuk Cloud SQL dan Redis
gcloud compute addresses create larita-psa-range --global --purpose=VPC_PEERING \
  --addresses=10.20.0.0 --prefix-length=16 --network=larita-vpc
gcloud services vpc-peerings connect --service=servicenetworking.googleapis.com \
  --ranges=larita-psa-range --network=larita-vpc

# Hanya port 3306 (MySQL) dan 6379 (Redis) yang boleh menuju rentang database
gcloud compute firewall-rules create larita-allow-data-ports --network=larita-vpc \
  --direction=EGRESS --action=ALLOW --rules=tcp:3306,tcp:6379 \
  --destination-ranges=10.20.0.0/16 --priority=1000
gcloud compute firewall-rules create larita-deny-data-other --network=larita-vpc \
  --direction=EGRESS --action=DENY --rules=all \
  --destination-ranges=10.20.0.0/16 --priority=1100

# ---------- 2. Cloud SQL for MySQL (IP privat saja, backup harian) ----------
DB_PASS="$(openssl rand -base64 18 | tr -d '/+=')"
gcloud sql instances create larita-sql --database-version=MYSQL_8_0 --edition=ENTERPRISE \
  --tier=db-g1-small --region="$REGION" \
  --network="projects/${PROJECT_ID}/global/networks/larita-vpc" --no-assign-ip \
  --backup-start-time=17:00 --enable-bin-log --retained-backups-count=7
gcloud sql databases create larita --instance=larita-sql --charset=utf8mb4 --collation=utf8mb4_unicode_ci
gcloud sql users create larita --instance=larita-sql --password="$DB_PASS"
DB_HOST="$(gcloud sql instances describe larita-sql --format='value(ipAddresses[0].ipAddress)')"

# ---------- 3. Memorystore for Redis (session, cache, queue) ----------
gcloud redis instances create larita-redis --size=1 --tier=basic --region="$REGION" \
  --redis-version=redis_7_2 --network=larita-vpc \
  --connect-mode=private-service-access --reserved-ip-range=larita-psa-range --enable-auth
REDIS_HOST="$(gcloud redis instances describe larita-redis --region="$REGION" --format='value(host)')"
REDIS_AUTH="$(gcloud redis instances get-auth-string larita-redis --region="$REGION" --format='value(authString)')"

# ---------- 4. Cloud Storage ----------
gcloud storage buckets create "gs://${MEDIA_BUCKET}" --location="$REGION" --uniform-bucket-level-access
gcloud storage buckets add-iam-policy-binding "gs://${MEDIA_BUCKET}" \
  --member=allUsers --role=roles/storage.objectViewer
gcloud storage buckets create "gs://${REPORT_BUCKET}" --location="$REGION" \
  --uniform-bucket-level-access --public-access-prevention
# Pindahkan gambar produk yang sudah ada (bila ada)
if compgen -G "public/images/products/*" > /dev/null; then
  gcloud storage cp public/images/products/* "gs://${MEDIA_BUCKET}/media/products/"
fi

# ---------- 5. Service account & IAM (least privilege) ----------
gcloud iam service-accounts create larita-run --display-name="Larita Cloud Run"
gcloud iam service-accounts create larita-scheduler --display-name="Larita Scheduler"
for ROLE in roles/secretmanager.secretAccessor roles/aiplatform.user roles/logging.logWriter roles/monitoring.metricWriter; do
  gcloud projects add-iam-policy-binding "$PROJECT_ID" --member="serviceAccount:${RUN_SA}" --role="$ROLE" --condition=None
done
for B in "$MEDIA_BUCKET" "$REPORT_BUCKET"; do
  gcloud storage buckets add-iam-policy-binding "gs://${B}" \
    --member="serviceAccount:${RUN_SA}" --role=roles/storage.objectAdmin
done

# ---------- 6. Secret Manager ----------
ADMIN_PASS="$(openssl rand -base64 12 | tr -d '/+=')"
printf '%s' "base64:$(openssl rand -base64 32)" | gcloud secrets create larita-app-key --data-file=-
printf '%s' "$DB_PASS"    | gcloud secrets create larita-db-pass --data-file=-
printf '%s' "$REDIS_AUTH" | gcloud secrets create larita-redis-auth --data-file=-
printf '%s' "$ADMIN_PASS" | gcloud secrets create larita-admin-pass --data-file=-

# ---------- 7. Build image ke Artifact Registry (Docker di Cloud Shell) ----------
gcloud artifacts repositories create "$REPO" --repository-format=docker --location="$REGION"
gcloud auth configure-docker "${REGION}-docker.pkg.dev" --quiet
docker build -t "$IMAGE" .
docker push "$IMAGE"

# ---------- 8. Konfigurasi bersama untuk semua komponen Cloud Run ----------
ENV_VARS="APP_NAME=LaritaBakery,APP_ENV=production,APP_DEBUG=false,APP_URL=https://${DOMAIN},\
APP_TIMEZONE=Asia/Jakarta,LOG_CHANNEL=stderr,LOG_LEVEL=info,\
DB_CONNECTION=mysql,DB_HOST=${DB_HOST},DB_PORT=3306,DB_DATABASE=larita,DB_USERNAME=larita,\
SESSION_DRIVER=redis,SESSION_SECURE_COOKIE=true,CACHE_STORE=redis,QUEUE_CONNECTION=redis,\
REDIS_CLIENT=phpredis,REDIS_HOST=${REDIS_HOST},REDIS_PORT=6379,\
MEDIA_DISK=media_gcs,MEDIA_URL=https://${DOMAIN}/media,REPORTS_DISK=reports_gcs,\
GOOGLE_CLOUD_PROJECT_ID=${PROJECT_ID},GOOGLE_CLOUD_STORAGE_BUCKET=${MEDIA_BUCKET},REPORTS_BUCKET=${REPORT_BUCKET},\
VERTEX_PROJECT=${PROJECT_ID},VERTEX_LOCATION=global,VERTEX_MODEL=${VERTEX_MODEL}"
SECRETS="APP_KEY=larita-app-key:latest,DB_PASSWORD=larita-db-pass:latest,REDIS_PASSWORD=larita-redis-auth:latest"
NET=(--network=larita-vpc --subnet=larita-subnet --vpc-egress=private-ranges-only)

# ---------- 9. Job migrate + seed admin, lalu jalankan sekali ----------
gcloud run jobs create larita-migrate --image="$IMAGE" --region="$REGION" "${NET[@]}" \
  --service-account="$RUN_SA" --set-env-vars="$ENV_VARS" --set-secrets="$SECRETS" \
  --args=php,artisan,migrate,--force --max-retries=0
gcloud run jobs execute larita-migrate --region="$REGION" --wait

gcloud run jobs create larita-seed --image="$IMAGE" --region="$REGION" "${NET[@]}" \
  --service-account="$RUN_SA" --set-env-vars="${ENV_VARS},ADMIN_EMAIL=${ADMIN_EMAIL}" \
  --set-secrets="${SECRETS},ADMIN_PASSWORD=larita-admin-pass:latest" \
  --args=php,artisan,db:seed,--force --max-retries=0
gcloud run jobs execute larita-seed --region="$REGION" --wait

# ---------- 10. Web service (hanya bisa diakses lewat Load Balancer) ----------
gcloud run deploy larita-web --image="$IMAGE" --region="$REGION" "${NET[@]}" \
  --service-account="$RUN_SA" --set-env-vars="$ENV_VARS" --set-secrets="$SECRETS" \
  --ingress=internal-and-cloud-load-balancing --allow-unauthenticated \
  --port=8080 --cpu=1 --memory=512Mi --concurrency=20 --min-instances=1 --max-instances=10

# ---------- 11. Worker pool (queue: tombol prediksi AI & ekspor laporan) ----------
WORKER_ARGS=(--image="$IMAGE" --region="$REGION" "${NET[@]}"
  --service-account="$RUN_SA" --set-env-vars="$ENV_VARS" --set-secrets="$SECRETS"
  --args=worker --instances=1)
gcloud run worker-pools deploy larita-worker "${WORKER_ARGS[@]}" \
  || gcloud beta run worker-pools deploy larita-worker "${WORKER_ARGS[@]}"

# ---------- 12. Job AI + Cloud Scheduler (21.00 WIB setiap hari) ----------
gcloud run jobs create larita-forecast --image="$IMAGE" --region="$REGION" "${NET[@]}" \
  --service-account="$RUN_SA" --set-env-vars="$ENV_VARS" --set-secrets="$SECRETS" \
  --args=php,artisan,forecast:run --task-timeout=900 --max-retries=1
gcloud run jobs add-iam-policy-binding larita-forecast --region="$REGION" \
  --member="serviceAccount:${SCHED_SA}" --role=roles/run.invoker
gcloud scheduler jobs create http larita-forecast-nightly --location="$REGION" \
  --schedule="0 21 * * *" --time-zone="Asia/Jakarta" --http-method=POST \
  --uri="https://${REGION}-run.googleapis.com/apis/run.googleapis.com/v1/namespaces/${PROJECT_ID}/jobs/larita-forecast:run" \
  --oauth-service-account-email="$SCHED_SA"

# ---------- 13. Load Balancer + Cloud CDN + SSL terkelola ----------
gcloud compute addresses create larita-ip --global
gcloud compute network-endpoint-groups create larita-neg --region="$REGION" \
  --network-endpoint-type=serverless --cloud-run-service=larita-web
gcloud compute backend-services create larita-backend --global --load-balancing-scheme=EXTERNAL_MANAGED
gcloud compute backend-services add-backend larita-backend --global \
  --network-endpoint-group=larita-neg --network-endpoint-group-region="$REGION"
gcloud compute backend-buckets create larita-media-backend --gcs-bucket-name="$MEDIA_BUCKET" --enable-cdn
gcloud compute url-maps create larita-urlmap --default-service=larita-backend
gcloud compute url-maps add-path-matcher larita-urlmap --path-matcher-name=media \
  --default-service=larita-backend --backend-bucket-path-rules="/media/*=larita-media-backend" \
  --new-hosts="$DOMAIN"
gcloud compute ssl-certificates create larita-cert --domains="$DOMAIN" --global
gcloud compute target-https-proxies create larita-https-proxy --url-map=larita-urlmap --ssl-certificates=larita-cert
gcloud compute forwarding-rules create larita-https --global --load-balancing-scheme=EXTERNAL_MANAGED \
  --address=larita-ip --target-https-proxy=larita-https-proxy --ports=443

# HTTP (port 80) dialihkan ke HTTPS
cat > /tmp/larita-http-redirect.yaml <<YAML
name: larita-http-redirect
defaultUrlRedirect:
  httpsRedirect: true
  redirectResponseCode: MOVED_PERMANENTLY_DEFAULT
YAML
gcloud compute url-maps import larita-http-redirect --global --source=/tmp/larita-http-redirect.yaml --quiet
gcloud compute target-http-proxies create larita-http-proxy --url-map=larita-http-redirect
gcloud compute forwarding-rules create larita-http --global --load-balancing-scheme=EXTERNAL_MANAGED \
  --address=larita-ip --target-http-proxy=larita-http-proxy --ports=80

# ---------- 14. Cloud Armor (rate limit halaman login) ----------
gcloud compute security-policies create larita-armor
gcloud compute security-policies rules create 1000 --security-policy=larita-armor \
  --expression="request.path.matches('/login')" --action=throttle \
  --rate-limit-threshold-count=20 --rate-limit-threshold-interval-sec=60 \
  --conform-action=allow --exceed-action=deny-429 --enforce-on-key=IP
gcloud compute backend-services update larita-backend --global --security-policy=larita-armor

echo "================================================================"
echo "Arahkan DNS A record ${DOMAIN} ke IP: $(gcloud compute addresses describe larita-ip --global --format='value(address)')"
echo "Sertifikat SSL aktif otomatis setelah DNS mengarah ke IP tersebut (bisa sampai ~1 jam)."
echo "Login admin: ${ADMIN_EMAIL}"
echo "Password admin: gcloud secrets versions access latest --secret=larita-admin-pass"
echo "================================================================"
