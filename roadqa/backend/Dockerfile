FROM python:3.12-slim

ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    ROADQA_DB_PATH=/data/roadqa.db

WORKDIR /app

COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt \
    && groupadd --system roadqa \
    && useradd --system --gid roadqa --home-dir /app roadqa \
    && mkdir -p /data \
    && chown roadqa:roadqa /data

COPY --chown=roadqa:roadqa roadqa ./roadqa

USER roadqa
EXPOSE 8000
CMD ["sh", "-c", "exec uvicorn roadqa.api:app --host 0.0.0.0 --port ${PORT:-8000}"]
