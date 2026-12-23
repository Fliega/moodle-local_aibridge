# Docker setup for a local trial

This setup adds a model server, Kafka-compatible streaming, ClickHouse and an S3-compatible store to an existing Moodle
development site, for example [moodle-docker](https://github.com/moodlehq/moodle-docker). It is not intended for
production: the ports are open, connections are not encrypted, and the password is an example.

```yaml
# compose.aibridge.yml
services:
  ollama:
    image: ollama/ollama:latest
    ports: ["11434:11434"]
    volumes: ["ollama:/root/.ollama"]
  redpanda:
    image: redpandadata/redpanda:latest
    command: ["redpanda", "start", "--overprovisioned", "--smp", "1", "--memory", "1G",
              "--kafka-addr", "PLAINTEXT://0.0.0.0:9092", "--advertise-kafka-addr", "PLAINTEXT://redpanda:9092"]
    ports: ["9092:9092"]
  clickhouse:
    image: clickhouse/clickhouse-server:latest
    ports: ["8123:8123"]
    environment:
      CLICKHOUSE_USER: coursepulse
      CLICKHOUSE_PASSWORD: change-me
  minio:
    image: minio/minio:latest
    command: ["server", "/data", "--console-address", ":9001"]
    ports: ["9000:9000", "9001:9001"]
volumes:
  ollama: {}
```

```sh
docker compose -f compose.aibridge.yml up -d
docker compose -f compose.aibridge.yml exec ollama ollama pull qwen2.5:3b
docker compose -f compose.aibridge.yml exec ollama ollama pull llama3.1:8b
docker compose -f compose.aibridge.yml exec ollama ollama pull nomic-embed-text
```

Set these values in the plugin settings:

| Setting | Value |
| --- | --- |
| Backend | OpenAI-compatible endpoint |
| Endpoint | `http://ollama:11434` |
| Allowed hosts | `ollama:11434` and `clickhouse:8123` |
| Storage driver | ClickHouse, with `http://clickhouse:8123` |
| ClickHouse user and password | The values from the compose file |
| Kafka brokers | `redpanda:9092`, if the PHP image contains the extension `rdkafka` |

The containers must share a Docker network with the Moodle container. The operations page shows the commands that create
the Kafka topics.
