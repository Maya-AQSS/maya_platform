#!/usr/bin/env bash
# Prueba del Job `views` (D17) con helm template: un chart consumidor mínimo, como el de una app.
# Uso: charts/maya-common/tests/views.sh   (necesita helm y python3 con PyYAML; kubeconform si está)
set -euo pipefail
COMMON="$(cd "$(dirname "$0")/.." && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT
fallos=0
check() { if eval "$2"; then printf '  ok    %s\n' "$1"; else printf '  FALLO %s\n' "$1"; fallos=$((fallos + 1)); fi; }

mkdir -p "$W/app/templates"
cat > "$W/app/Chart.yaml" <<EOF
apiVersion: v2
name: maya-prueba
type: application
version: 1.0.0
dependencies:
  - name: maya-common
    version: ">=0.3.0"
    repository: file://$COMMON
EOF
echo '{{ include "maya-common.all" . }}' > "$W/app/templates/all.yaml"
cat > "$W/values.yaml" <<'EOF'
image: { tag: 1.0.0 }
vault:
  keys: [APP_KEY, DB_PASSWORD, FDW_ODOO_PASSWORD, MAYA_APPS_VIEWS_PASSWORD]
config:
  DB_HOST: 10.224.237.252
  FDW_ODOO_HOST: 10.224.237.252
  FDW_ODOO_DATABASE: maya_erp
networkPolicy:
  egress:
    cidrs: [{ cidr: 10.224.237.252/32, ports: [5432] }]
storage: { enabled: true }
views: { enabled: true }
ingress: { host: prueba.ceedcv, apiHost: api.prueba.ceedcv }
EOF
helm dependency build "$W/app" >/dev/null
render() { helm template maya-prueba "$W/app" -n maya-prueba -f "$W/values.yaml" "$@"; }

# Resumen de lo renderizado: tipo, nombre, hook, peso y, por pod, claves de Vault y volúmenes
resumen() { python3 -c '
import sys, yaml
for d in yaml.safe_load_all(sys.stdin):
    if not d:
        continue
    a = d["metadata"].get("annotations") or {}
    line = [d["kind"], d["metadata"]["name"], a.get("helm.sh/hook", "-"), a.get("helm.sh/hook-weight", "-")]
    if d["kind"] in ("Deployment", "Job"):
        pod = d["spec"]["template"]
        tpl = (pod["metadata"].get("annotations") or {}).get("vault.hashicorp.com/agent-inject-template-config", "")
        line += ["views-key" if "MAYA_APPS_VIEWS_PASSWORD" in tpl else "-",
                 "pvc" if any("persistentVolumeClaim" in v for v in pod["spec"].get("volumes", [])) else "-",
                 " ".join(pod["spec"]["containers"][0].get("args") or [])]
    if d["kind"] == "NetworkPolicy":
        line += [d["spec"]["podSelector"].get("matchLabels", {}).get("app.kubernetes.io/component", "*"),
                 ",".join(t["to"][0]["ipBlock"]["cidr"] for t in d["spec"]["egress"] if "ipBlock" in t["to"][0])]
    print(" ".join(line))'; }

render | tee "$W/out.yaml" | resumen > "$W/r.txt"
check "Job views: worker, artisan maya:views, hook antes de migrate" \
  "grep -q '^Job maya-prueba-views post-install,pre-upgrade -10 views-key - artisan maya:views$' $W/r.txt && grep -q '^Job maya-prueba-migrate post-install,pre-upgrade -5 - pvc migrate$' $W/r.txt"
check "NetworkPolicy del Job (hook, antes que él) hacia PostgreSQL" \
  "grep -q '^NetworkPolicy maya-prueba-views post-install,pre-upgrade -11 views 10.224.237.252/32$' $W/r.txt"
check "solo el Job views recibe la contraseña de maya_apps_views" \
  "[ \"\$(grep -c views-key $W/r.txt)\" = 1 ]"
check "el Job views no monta el PVC de ficheros" "grep -q '^Job maya-prueba-views .* views-key - ' $W/r.txt"

render --set views.enabled=false | resumen > "$W/off.txt"
check "views.enabled=false: ni Job ni NetworkPolicy views" "! grep -q -- '-views ' $W/off.txt"

check "views.enabled sin la clave en vault.keys: no se renderiza" \
  "! render --set 'vault.keys={APP_KEY}' > /dev/null 2> $W/err.txt && grep -q 'views.enabled necesita MAYA_APPS_VIEWS_PASSWORD' $W/err.txt"

render --set vault.enabled=false --set secret.externalName=s --set 'views.networkPolicy.cidrs[0].cidr=10.0.0.1/32' > "$W/dev.yaml"
check "sin Vault: Secret externo; views.networkPolicy.cidrs manda" \
  "python3 -c '
import sys, yaml
docs = {(d[\"kind\"], d[\"metadata\"][\"name\"]): d for d in yaml.safe_load_all(open(sys.argv[1])) if d}
job = docs[(\"Job\", \"maya-prueba-views\")][\"spec\"][\"template\"][\"spec\"][\"containers\"][0]
assert job[\"envFrom\"] == [{\"secretRef\": {\"name\": \"s\"}}]
np = docs[(\"NetworkPolicy\", \"maya-prueba-views\")]
assert [t[\"to\"][0][\"ipBlock\"][\"cidr\"] for t in np[\"spec\"][\"egress\"] if \"ipBlock\" in t[\"to\"][0]] == [\"10.0.0.1/32\"]
' $W/dev.yaml"

# Lo que ve cada pod de backend con un Secret externo que trae la clave: `env` gana a `envFrom`.
# Salida: <tipo>/<componente> <origen de la clave> <¿monta el token?> <variables repetidas en env>
claves() { python3 -c '
import sys, yaml
for d in yaml.safe_load_all(sys.stdin):
    if not d or d["kind"] not in ("Deployment", "Job"):
        continue
    pod = d["spec"]["template"]["spec"]
    c = pod["containers"][0]
    env = c.get("env") or []
    names = [e["name"] for e in env]
    secrets = [s["secretRef"]["name"] for s in c.get("envFrom", []) if "secretRef" in s]
    own = [e for e in env if e["name"] == "MAYA_APPS_VIEWS_PASSWORD"]
    if own and "valueFrom" in own[0]:
        origin = "propio:" + own[0]["valueFrom"]["secretKeyRef"]["name"]
    elif own:
        origin = "vacia" if own[0]["value"] == "" else "en-claro"
    else:
        origin = "secret:" + ",".join(secrets) if secrets else "-"
    print(d["kind"] + "/" + c["name"], origin, ",".join(secrets) or "-", str(pod.get("automountServiceAccountToken")).lower(), len(names) - len(set(names)))'; }

sin_vault=(--set vault.enabled=false --set secret.externalName=general --set scheduler.enabled=true
           --set 'api.extraEnv[0].name=PROPIA' --set-string 'api.extraEnv[0].value=1')
render "${sin_vault[@]}" > "$W/ext.yaml"
claves < "$W/ext.yaml" | sort > "$W/ext.txt"
cat > "$W/ext.ok" <<'EOF'
Deployment/api vacia general false 0
Deployment/reverb vacia general false 0
Deployment/scheduler vacia general false 0
Deployment/web - - false 0
Deployment/worker vacia general false 0
Job/migrate vacia general false 0
Job/views secret:general general false 0
EOF
check "sin Vault: solo el Job views recibe la contraseña; nadie monta el token de la ServiceAccount" \
  "diff $W/ext.ok $W/ext.txt"
check "sin Vault: api conserva sus extraEnv, y reverb y migrate lo suyo" \
  "grep -q 'name: PROPIA' $W/ext.yaml && grep -q 'name: MAYA_REVERB_PORT' $W/ext.yaml && grep -q 'name: MAYA_WAIT_FOR_DB' $W/ext.yaml"

render "${sin_vault[@]}" --set views.secretName=vistas > "$W/own.yaml"
check "views.secretName: el Job views la toma de su Secret y conserva el general" \
  "diff <(sed 's/^Job.views .*/Job\/views propio:vistas general false 0/' $W/ext.ok) <(claves < $W/own.yaml | sort)"

check "con Vault: sin entradas de la contraseña en env y con el token montado" \
  "! grep -q 'name: MAYA_APPS_VIEWS_PASSWORD' $W/out.yaml && [ \"\$(claves < $W/out.yaml | awk '{print \$4}' | sort | uniq -c | xargs)\" = '1 false 5 true' ]"
render --set serviceAccount.automountServiceAccountToken=false > "$W/token-no.yaml"
render "${sin_vault[@]}" --set serviceAccount.automountServiceAccountToken=true > "$W/token-si.yaml"
check "serviceAccount.automountServiceAccountToken manda en los dos sentidos" \
  "! claves < $W/token-no.yaml | grep -q ' true ' && claves < $W/token-si.yaml | grep -q '^Deployment/api .* true '"

if command -v kubeconform >/dev/null 2>&1; then
  check "kubeconform" "kubeconform -strict -summary $W/out.yaml $W/dev.yaml $W/ext.yaml $W/own.yaml > $W/kc.txt 2>&1"
fi

[ "$fallos" = 0 ] && echo "views.sh: todo bien" || { echo "views.sh: $fallos fallos"; exit 1; }
