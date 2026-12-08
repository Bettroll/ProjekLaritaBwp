#!/usr/bin/env bash
# =============================================================================
# Larita Bakery — hubungkan GitHub Actions ke GCP tanpa file kunci
# (Workload Identity Federation, Fase 7.1). Jalankan sekali di Cloud Shell.
# =============================================================================
set -euo pipefail

PROJECT_ID="isi-project-id"
GH_REPO="Bettroll/ProjekLaritaBwp"

PROJECT_NUMBER="$(gcloud projects describe "$PROJECT_ID" --format='value(projectNumber)')"
DEPLOY_SA="larita-deploy@${PROJECT_ID}.iam.gserviceaccount.com"

gcloud iam service-accounts create larita-deploy --display-name="Larita GitHub Deploy" --project="$PROJECT_ID"
for ROLE in roles/run.admin roles/artifactregistry.writer; do
  gcloud projects add-iam-policy-binding "$PROJECT_ID" --member="serviceAccount:${DEPLOY_SA}" --role="$ROLE" --condition=None
done
# Boleh men-deploy sebagai larita-run saja (bukan semua service account di project)
gcloud iam service-accounts add-iam-policy-binding "larita-run@${PROJECT_ID}.iam.gserviceaccount.com" \
  --member="serviceAccount:${DEPLOY_SA}" --role=roles/iam.serviceAccountUser --project="$PROJECT_ID"

gcloud iam workload-identity-pools create github --location=global --project="$PROJECT_ID"
gcloud iam workload-identity-pools providers create-oidc github-provider \
  --location=global --workload-identity-pool=github --project="$PROJECT_ID" \
  --issuer-uri="https://token.actions.githubusercontent.com" \
  --attribute-mapping="google.subject=assertion.sub,attribute.repository=assertion.repository,attribute.ref=assertion.ref" \
  --attribute-condition="assertion.repository=='${GH_REPO}' && assertion.ref=='refs/heads/main'"

gcloud iam service-accounts add-iam-policy-binding "$DEPLOY_SA" --role=roles/iam.workloadIdentityUser \
  --project="$PROJECT_ID" \
  --member="principalSet://iam.googleapis.com/projects/${PROJECT_NUMBER}/locations/global/workloadIdentityPools/github/attribute.repository/${GH_REPO}"

echo "Simpan tiga nilai ini di GitHub → Settings → Secrets and variables → Actions → tab Variables:"
echo "GCP_PROJECT_ID   = ${PROJECT_ID}"
echo "GCP_WIF_PROVIDER = projects/${PROJECT_NUMBER}/locations/global/workloadIdentityPools/github/providers/github-provider"
echo "GCP_DEPLOY_SA    = ${DEPLOY_SA}"
