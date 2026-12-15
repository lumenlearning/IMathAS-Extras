# OP-1341 — Run pandoc with `--sandbox` in the pandoc service

| Field | Value |
|---|---|
| Created | 2026-12-02 |
| Version | 1.2 |
| Version Notes | Agent phases marked complete. Added the table border bookmark change required by pandoc 3.14 (§6). |
| Jira | [OP-1341](https://lumenlearning.atlassian.net/browse/OP-1341) (Bug) |
| Target sprint / project | Quarter Pounder - OP |
| Repo / base branch | `lumenlearning/IMathAS-Extras`, `master` |
| Service | pandoc (`dev-pandoc`, `staging-pandoc`, `prod-pandoc` ECS clusters) |
| Infrastructure module | `lumen-infra/lumen-projects/pandoc-app` (no changes required) |
| Status | Agent phases complete; human operator phase pending |

---

## Problem

`POST /html2docx.php` writes caller-supplied HTML to a file and runs pandoc
on it. Pandoc fetches every resource the input references (`<img src>`):
local files, relative paths, and `http(s)` URLs. It embeds the bytes in the
returned `.docx`. That makes the endpoint a server-side request forgery
and local file read primitive. A request with
`<img src="http://169.254.170.2/v2/credentials/...">` returns the ECS
task role credentials (`prod-pandoc-ecs-task-role`). A request with
`<img src="/proc/self/environ">` returns the container environment.

The endpoint is public (public ALB), and OHM posts to it directly from
the teacher's browser (`course/printlayoutword.php` →
`ohm_print_options_word_convert_form()`), so the request body is fully
attacker-controlled.

## Acceptance criteria (from Jira)

- Every pandoc invocation in the pandoc service runs with `--sandbox`.
- An HTML input containing `<img src="http://169.254.170.2/...">`,
  `<img src="/proc/self/environ">` and `<img src="file:///etc/passwd">`
  produces a docx that contains none of that content, and pandoc makes no
  outbound request to those targets.
- Normal conversions (including inline/base64 data-URI images) still work.
- Deployed to prod and the running prod-pandoc tasks are replaced.

## Technical context

### Pandoc call sites

All in `pandoc/html2docx.php`:

| Line | Path | Command |
|---|---|---|
| 116 | `convertsvg` set | HTML → TeX |
| 117 | `convertsvg` set | TeX → docx with `pagebreak.php` filter |
| 119 | default | HTML → docx with `pagebreak.php` and `tableborders.php` filters |

The `convertsvg` path depends on `uniconvertor`, which the image does not
install, so it does not produce images today. Its TeX step is a second
file-read vector (LaTeX `\input{...}`), and `--sandbox` closes it too.

### `--sandbox` behavior by pandoc build

Verified locally against the input in [Verification](#verification):

| Pandoc build | Result with `--sandbox` |
|---|---|
| Debian trixie package 3.1.11.1 (what `Dockerfile-pandoc` installs today) | **Fails** for docx output: `Could not find data file data/data/docx/[Content_Types].xml`. The Debian build does not embed pandoc's data files, and the sandbox blocks reading them from `/usr/share/pandoc`. `--reference-doc` does not help. |
| Upstream release 3.1.1 – 3.2.1 | Blocks local files, relative paths and network. **Also blocks `data:` URIs.** |
| Upstream release 3.5, 3.7, 3.14 | Blocks local files, relative paths and network. **Allows `data:` URIs.** Math (`<m:oMath>`) still converts. |

Filters passed with `--filter` still run under `--sandbox` (the sandbox
limits pandoc's readers and writers, not filter processes).

### Images the service must keep embedding

1. **asciisvg graphs.** `svgfiltersscrcallback()` /
   `svgfilterscriptcallback()` render `<embed>` graphs to
   `./imgs/{uniqid}{n}.png` and emit `<img src="imgs/...png">`. Pandoc
   reads these as local files, which `--sandbox` blocks.
2. **Question images hosted by OHM.** `printlayoutword.php` rewrites
   root-relative `<img src="/...">` to absolute URLs on the OHM host, and
   question images point at the OHM website-data bucket
   (`{S3_MAIN_BUCKET_NAME}.s3.amazonaws.com/qimages/...`). Pandoc fetches
   these over the network, which `--sandbox` blocks.

Images from any other host (for example, external URLs typed into
question text by authors) are not embedded. The docx shows their alt text.

### Infrastructure

- Task role `{env}-pandoc-ecs-task-role` has ECS Exec and
  `ssm:GetParameters*` on `/lumen-services/{region}/{env}/pandoc/*`.
- The webapp security group allows all egress (`0.0.0.0/0`), which the
  allowlisted image fetch needs for S3 and OHM.
- The container definition is owned by the deploy pipeline
  (`ignore_changes = [container_definitions]`). `deploy/ecs_deploy.sh`
  sets `PARAMETER_STORE_PREFIX_LIST=/lumen-services/us-west-2/{env}/pandoc`
  and `AWS_REGION` on the container at every deploy, but the pandoc image
  has no entrypoint that reads them, and no parameters exist under that
  prefix. Livepoll's image loads its parameters with
  `docker/livepoll-entrypoint.sh`.
- SSM parameters for this repo's services are defined in
  `deploy/terraform/{project}/parameter_store.tf`.
  `.github/workflows/shared-deploy.yml` (called by `tag-deploy-pandoc`
  and `manual-deploy`) runs `terraform-deploy.yml` (plan, then
  auto-apply) before the `ecs-deploy` job, so every deploy applies the
  project's terraform first. `deploy/terraform/pandoc/` holds only the
  provider, variables and the prefix locals.
- Deploys run through `.github/workflows/tag-deploy-pandoc.yml` →
  `shared-deploy.yml` → `deploy/ecs_deploy.sh` (`fabfuel/ecs-deploy`,
  `linux/amd64` images).

## Design

### 1. Install upstream pandoc 3.14

`docker/Dockerfile-pandoc` drops `pandoc` from the apt package list. It
downloads `pandoc-3.14-1-amd64.deb` from the
[jgm/pandoc 3.14 release](https://github.com/jgm/pandoc/releases/tag/3.14),
verifies it against the pinned SHA-256
(`dedb81f20345b76d7168ba551d90abceb707977fece789a79874094fe3833915`), and
installs it with `dpkg -i`. The binary stays at `/usr/bin/pandoc`, so the
`exec()` paths do not change.

### 2. `--sandbox` on every pandoc call

All three `exec('/usr/bin/pandoc ...')` calls gain `--sandbox`.

### 3. Inline asciisvg graphs as data URIs

The two asciisvg callbacks still write the PNG to `./imgs/` (existing
cleanup unchanged). They return
`<img src="data:image/png;base64,...">` built from that file instead of
the relative path.

### 4. Allowlisted fetch of OHM-hosted images

A new file, `pandoc/remoteimages.php`, rewrites `<img src="https://...">`
in the HTML before it is written to disk. For each image whose URL passes
every check, it fetches the bytes in PHP and replaces `src` with a data
URI. It leaves every other `src` unchanged, and pandoc's sandbox then
drops that image.

Checks, all required:

| Check | Rule |
|---|---|
| Scheme | `https` only |
| Host | Exact, case-insensitive match against the allowlist (no suffix or wildcard matching) |
| Port | Default (443) only |
| Redirects | Not followed |
| Response | HTTP 200 |
| Time | `CURLOPT_TIMEOUT` of 10 s per image, so a stalled connection cannot hold an Apache worker |

TLS certificate validation binds the connection to the allowlisted
hostname, and every allowlisted host is Lumen-owned, so the fetch cannot
be pointed at an internal address without control of Lumen or AWS DNS
and a valid certificate. Resolved-address filtering, per-request fetch
counts and body-size caps are not needed: pandoc previously fetched the
same hosts with no such limits, and PHP's `memory_limit` bounds a single
oversized response.

A failed check or failed fetch leaves the `<img>` as it was. That only
loses the image. `--sandbox` is the security boundary, so a URL the regex
misses cannot cause a fetch.

### 5. Allowlist in Parameter Store

The allowlist is configuration, not code. `remoteimages.php` reads it
from the `IMAGE_HOST_ALLOWLIST` environment variable: a comma-separated
list of hostnames, trimmed and lowercased. When the variable is unset
or empty, the allowlist is empty and no image is fetched (pandoc's
sandbox drops them).

- **Parameter.** `deploy/terraform/pandoc/parameter_store.tf` defines
  `${local.parameter_store_prefix}/IMAGE_HOST_ALLOWLIST` as a `String`
  with `ignore_changes = [value]`, as
  `deploy/terraform/livepoll/parameter_store.tf` does. The initial value
  is the real host list for the environment, looked up by
  `var.environment` in a local map holding the values in the table below,
  so the first deploy embeds images with no manual step. Later changes
  are made in Parameter Store directly; terraform does not overwrite
  them.
- **Entrypoint.** `Dockerfile-pandoc` copies
  `docker/livepoll-entrypoint.sh` (unchanged) to
  `/usr/bin/docker-entrypoint.sh`, sets it as `ENTRYPOINT`, and sets
  `CMD ["apache2-foreground"]` (a new `ENTRYPOINT` clears the base
  image's `CMD`). The script exports every parameter under
  `PARAMETER_STORE_PREFIX_LIST` as an environment variable, then execs
  Apache, and PHP reads it with `getenv()`. If the prefix list is set
  but has no parameters, the script exits non-zero and the task fails to
  start. The deploy pipeline applies `deploy/terraform/pandoc` before
  deploying the image, so the parameter exists by the time the new task
  starts. When `PARAMETER_STORE_PREFIX_LIST` is unset (local Docker), the
  script skips Parameter Store.
- **IAM.** The task role already allows `ssm:GetParameters` and
  `ssm:GetParametersByPath` on the pandoc prefix. No lumen-infra change.

Values per pandoc environment. Each lists the hosts OHM emits in print
HTML for the OHM environments that post to it. OHM builds bucket URLs in
virtual-hosted form, `https://{S3_MAIN_BUCKET_NAME}.s3.amazonaws.com/...`,
and rewrites root-relative paths to its own host.

| Pandoc environment | Called by OHM environment(s) | `IMAGE_HOST_ALLOWLIST` |
|---|---|---|
| prod | prod | `ohm.lumenlearning.com,ohm-website-data.s3.amazonaws.com` |
| staging | dev, staging | `ohm-dev.preprod.ludev.team,ohm-stg.preprod.ludev.team,lumom-stg-website-data.s3.amazonaws.com` |
| dev | none (OHM dev posts to pandoc staging) | same as staging |

Reference hosts for every OHM environment, for setting the value if
another OHM environment starts posting to this service:

| OHM environment | OHM host | Bucket host (`S3_MAIN_BUCKET_NAME`) |
|---|---|---|
| prod | `ohm.lumenlearning.com` | `ohm-website-data.s3.amazonaws.com` |
| staging | `ohm-stg.preprod.ludev.team` | `lumom-stg-website-data.s3.amazonaws.com` |
| dev | `ohm-dev.preprod.ludev.team` | `lumom-stg-website-data.s3.amazonaws.com` |
| prod-exemplar | `ohm.one.lumenlearning.com` | `prod-exemplar-lumen-ohm-website-data.s3.amazonaws.com` |
| staging-exemplar | `ohm-staging.preprod-exemplar.ludev.team` | `staging-exemplar-lumen-ohm-website-data.s3.amazonaws.com` |
| dev-exemplar | `ohm-dev.preprod-exemplar.ludev.team` | `dev-exemplar-lumen-ohm-website-data.s3.amazonaws.com` |

OHM hosts are the canonical `app_domain` values from the lumen-infra
`accounts/*/us-west-2/{env}/ohm-dns` roots. Bucket names are each
environment's `S3_MAIN_BUCKET_NAME` SSM parameter under
`/lumen-services/us-west-2/{env}/ohm/`. Every bucket is in us-west-2 and
serves `qimages/` objects to anonymous `GET` on the virtual-hosted URL
with HTTP 200 and no redirect.

### 6. Table border bookmarks

Pandoc 3.14 writes a table's id as a hidden bookmark, prefixing its name
with `_` (`_tableBorders1`). `addDocxTableBorders()` in
`pandoc/docxtableborders.php` matches bookmark names with an optional
leading underscore, so tables with the `table-borders` class keep their
cell borders.

### 7. Docs

`README.md` (pandoc server section) states that pandoc must be an
upstream release build ≥ 3.5, because the service runs it with
`--sandbox`. It also describes `IMAGE_HOST_ALLOWLIST`.

## Out of scope

- Credential response for the 2026-12-02 incident (revoking
  `prod-pandoc-ecs-task-role` sessions, GuardDuty finding
  `36d11b47d957aa530eed08b9c522d01a`).
- Narrowing the task role's permissions or the webapp security group's
  egress.
- Changes in `lumenlearning/ohm`. Its `ohm/docs/background/pandoc.md`
  can note the allowlist in a separate change.
- Removing the non-functional `convertsvg` path.

## Implementation phases

### Phase 1 — Image and sandbox (AI agent) — Complete

- Dockerfile: upstream pandoc 3.14 `.deb` with SHA-256 check.
- `--sandbox` on the three pandoc calls.
- asciisvg callbacks return data URIs.

### Phase 2 — Allowlisted image fetch (AI agent) — Complete

- `pandoc/remoteimages.php` with the checks above, reading
  `IMAGE_HOST_ALLOWLIST`, wired into `html2docx.php` before
  `file_put_contents($filename.'.html', ...)`.
- `Dockerfile-pandoc` entrypoint and `CMD`.
- `docxtableborders.php` bookmark match (§6).
- `deploy/terraform/pandoc/parameter_store.tf`; `terraform fmt` and
  `terraform validate` pass.
- README update.

### Phase 3 — Local verification (AI agent) — Complete

Build the image with `docker build` under a new tag and run it as a new
container on an unused port, with `IMAGE_HOST_ALLOWLIST` passed by
`docker run -e` (`PARAMETER_STORE_PREFIX_LIST` unset). Existing containers
are not touched. Run the checks in [Verification](#verification) and
record results in the PR.

### Phase 4 — Review, parameters, deploy, prod verification (human operator) — Not started

The deploy pipeline creates the `IMAGE_HOST_ALLOWLIST` parameter before
it deploys the image (see [§5](#5-allowlist-in-parameter-store)).

## Verification

Each check runs against the locally built image:

1. **SSRF / file read.** POST `html` containing
   `<img src="http://169.254.170.2/v2/credentials/x">`,
   `<img src="http://<local listener>/creds">`,
   `<img src="/proc/self/environ">`, `<img src="file:///etc/passwd">`
   and `<img src="imgs/x.png">`. The docx contains no `word/media`
   entries for them, `document.xml` has no passwd/environ content, and
   the local listener receives no request.
2. **Allowlist bypass attempts.** `https://` URLs on a non-allowlisted
   host, an allowlisted host with a non-default port, and `http://` on an
   allowlisted host are not fetched.
3. **Data URI.** A base64 PNG data-URI image is embedded.
4. **asciisvg graph.** An `<embed ... script="...">` graph is embedded as
   PNG media.
5. **Allowlisted image.** A public `qimages/` object on
   `ohm-website-data.s3.amazonaws.com` is embedded.
6. **Filters.** A `<p>PAGEBREAK</p>` paragraph becomes a page break, and
   a `table-borders` table gets cell borders.
7. **Math.** `\\(x^2\\)` becomes `<m:oMath>`.

## Rollback

Redeploy the previous image tag. It ignores `IMAGE_HOST_ALLOWLIST`, so
the parameter can stay in place.
