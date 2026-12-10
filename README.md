# Meeting AI Platform

Upload a meeting recording and get back a transcript with speakers and timestamps, a written summary, and a list of action items with owners and due dates.

**Live:** https://meetingai-ng.duckdns.org

Built with Laravel 13, React (Inertia), and the Google Gemini API. Deployed on AWS: EC2 with Docker Compose behind Nginx and HTTPS, recordings in S3.

---

## Features

- **Large uploads**: audio or video (MP3, WAV, M4A, OGG, MP4, MOV, WEBM, MKV, AVI), sent in 5 MB chunks and merged on the server
- **Transcription**: timestamped segments, speakers separated by voice, then named from what is said in the meeting (self-introductions, people addressing each other)
- **AI summary**: a short summary plus key points
- **Action items**: extracted from the conversation with an owner and a due date when one is mentioned; can be reassigned and checked off
- **Editable transcript**: fix a speaker name or a wrong word after the AI pass
- **Live progress**: each processing stage appears in the browser as it happens, over WebSockets (Laravel Reverb)
- **Teams**: share meetings with team members; action items can be assigned to them
- **Sharing**: read-only links with an expiry date
- **Exports**: meeting as PDF, meetings as an `.ics` calendar feed
- **Notifications**: email when processing finishes, optional Slack webhook

## Tech stack

| Layer | Tools |
|---|---|
| Backend | Laravel 13, PHP 8.3, queued jobs, Laravel Reverb |
| Frontend | React, Inertia.js, Tailwind CSS, Vite |
| AI | Google Gemini API (`gemini-2.5-flash` by default) |
| Media | FFmpeg (audio extraction from video) |
| Data | MySQL 8, Redis |
| Infrastructure | AWS EC2, S3, IAM roles, Elastic IP, Docker Compose, Nginx, Let's Encrypt |
| Quality | Pest (122 tests), Laravel Pint, GitHub Actions CI |

## How a recording is processed

`ProcessMeetingJob` runs on the queue and moves the meeting through these stages. Each stage is broadcast to the browser.

1. **Extract audio**: FFmpeg pulls the audio track out of video files
2. **Transcribe**: Gemini returns timestamped segments, labelling speakers `Speaker A`, `Speaker B`, ... by voice only
3. **Identify speakers**: a second Gemini call names each label, but only from evidence in the transcript; weak evidence keeps the generic label
4. **Summarize**: Gemini writes the summary and extracts action items

The job is safe to retry: each stage replaces its previous output instead of inserting duplicates. A scheduled command (`meetings:fail-stuck`, every 10 minutes) marks meetings as failed if a worker died part way through.

## Architecture

```mermaid
flowchart LR
    U[Browser] -->|HTTPS 443| N[Nginx<br/>Let's Encrypt]
    N -->|/app/ WebSocket| R[Reverb :8080]
    N -->|everything else| A[Laravel app :8000]

    subgraph EC2 ["AWS EC2 (Docker Compose)"]
        N
        A
        R
        Q[Queue worker]
        S[Scheduler]
        M[(MySQL)]
        D[(Redis)]
    end

    A -->|save meeting, queue job| M
    Q -->|run ProcessMeetingJob| M
    Q -->|transcribe, summarize| G[Gemini API]
    A -->|store recording| B[(S3 bucket)]
    Q -->|download for FFmpeg| B
    U -.->|presigned URL, audio playback| B
    Q -->|progress events| R
    S -->|meetings:fail-stuck| M
    A --> D
```

- **Nginx is the only public entry point.** Security Group allows 22 (SSH, from one IP), 80, and 443. The app and Reverb ports are bound to `127.0.0.1`, so Laravel can safely trust the proxy headers (`trustProxies(at: '*')`).
- **One image, four roles.** `app`, `queue`, `reverb`, and `scheduler` all run the same image built from `Dockerfile`, each with a different command.
- **Recordings are in a private S3 bucket.** Uploads are merged on the server, then moved to S3. The queue worker downloads a temporary copy for FFmpeg and deletes it afterwards. The audio player gets a presigned URL that expires after 30 minutes.
- **No AWS keys anywhere.** The instance has an IAM role that can only list, read, write and delete objects in that one bucket. The metadata hop limit is 2 so containers can reach the instance's credentials.
- **Sign-up is closed on the demo server.** Each upload uses my Gemini quota, so `REGISTRATION_ENABLED=false` hides the sign-up link and returns 404 for `/register`. Demo accounts are created by hand.
- **Containers talk by service name.** Inside Docker, Laravel reaches MySQL at `mysql:3306` and Reverb at `reverb:8080`; the browser reaches Reverb through Nginx at `wss://<domain>/app/`.

## Running locally

Requires PHP 8.3, Composer, Node 20+, FFmpeg, and Docker (for MySQL and Redis).

```bash
composer install && npm install
cp .env.example .env
php artisan key:generate
# set GEMINI_API_KEY in .env

docker compose up -d          # MySQL on 127.0.0.1:3307, Redis on 127.0.0.1:16379
php artisan migrate
composer run dev              # app, queue, Reverb, scheduler, Vite, and log tail together
```

Open http://localhost:8000.

## Deployment (AWS EC2)

The production setup, step by step:

1. **EC2**: Ubuntu, `t3.small` (2 vCPU, 2 GB RAM), 20 GB gp3 disk, 2 GB swap file
2. **Elastic IP** attached to the instance, so the address survives stop and start
3. **Domain**: a DNS A record pointing to the Elastic IP
4. **Security Group**: 22 from my IP only, 80 and 443 from anywhere
5. **S3 + IAM**: a private bucket in the same region, an IAM role for EC2 with an inline policy limited to that bucket, attached to the instance, and the instance metadata hop limit set to 2
6. **App**: clone the repo, fill in `.env` (see the server section at the end of `.env.example`), then

   ```bash
   # lets plain `docker compose` read both files
   echo 'COMPOSE_FILE=docker-compose.yml:docker-compose.server.yml' >> .env

   docker compose up -d --build
   docker compose run --rm app composer install --no-dev --optimize-autoloader
   docker compose run --rm app php artisan key:generate
   docker compose run --rm app php artisan migrate --force
   docker compose run --rm app php artisan storage:link

   # the image has no Node; build the frontend with a throwaway container
   docker run --rm -u "$(id -u):$(id -g)" -e HOME=/tmp -v "$PWD":/app -w /app \
     node:22-alpine sh -c "npm ci && npm run build"
   ```

7. **Nginx + HTTPS**: copy `deploy/nginx/meeting-ai.conf` to `/etc/nginx/sites-available/`, enable it, then

   ```bash
   sudo certbot --nginx -d <your-domain> --redirect
   ```

   Certbot renews the certificate automatically.

`VITE_*` values are compiled into the JavaScript at build time, so rebuild the frontend after changing them.

### Updating

```bash
git pull
docker compose up -d --build
docker compose restart app queue reverb   # long-running workers load code at start
```

## Problems found in production

These all worked on my laptop and only failed after deploying. Each one is fixed and most are covered by a test.

| Symptom | Cause | Fix |
|---|---|---|
| Upload stuck at 0% | `crypto.randomUUID()` only exists on HTTPS or localhost; the server was plain HTTP at first | Fallback using `crypto.getRandomValues()`, then HTTPS |
| Transcription failed at random | Gemini 2.5 sometimes returns several response parts (including "thought" parts); the SDK's `->text()` only accepts one | Join the text parts and skip thoughts |
| Queue worker died with no error, meeting stuck | `Concurrency::run()` serialized the whole job object (via `$this`) for the child process and hit the 128 MB memory limit | Call the two Gemini requests one after the other |
| Retries could never succeed | A failed run had already saved the transcript; the retry hit a unique key | Each stage deletes its old output first, so the job is idempotent |
| Progress steps all appeared at the end | Broadcast events went through the queue, and the only worker was busy with the job | `ShouldBroadcastNow` |
| Queue and Reverb crashed on boot | They started before MySQL accepted connections | MySQL healthcheck plus `depends_on: condition: service_healthy` |
| Every line labelled with the uploader's name | The transcription prompt passed the participant list; with one name, Gemini used it for everyone | Separate speakers by voice first, name them in a second step from evidence only |
| Transcript shown as raw JSON | Past one minute, Gemini wrote timestamps like `1.00.734`, which is not valid JSON | Repair `minutes.seconds` timestamps before decoding |
| Pages broken behind HTTPS | Laravel saw plain HTTP from Nginx and generated `http://` URLs (mixed content) | Trust the proxy headers; keep app ports on localhost |
| Recordings over 2 MB fail to upload | The PHP image has no `php.ini`; the default 2 MB limit rejects the 5 MB chunks | Set `upload_max_filesize` and `post_max_size` in the Dockerfile |

## Known limitations

- **Speaker names depend on the audio.** Separation is done by voice, so similar voices (or synthetic test audio) can be merged into one speaker. Names are only assigned when the conversation gives clear evidence; otherwise the transcript keeps `Speaker A`, `Speaker B`. Speakers can be corrected with **Edit transcript**.
- **Timestamps are estimated by Gemini** and can drift on longer recordings.
- **Single server.** MySQL runs in a container on the same machine as the app.

## Testing

```bash
php artisan test --parallel
./vendor/bin/pint --test
```

GitHub Actions runs Pint, the test suite, and `npm run build` on pushes and pull requests to `main`.

## Roadmap

- Deploy automatically from GitHub Actions after tests pass
- CloudWatch logs and alarms
