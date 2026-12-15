FROM python:3.12-slim AS deps
COPY requirements.txt /tmp/
RUN pip install --no-cache-dir --prefix=/install -r /tmp/requirements.txt
FROM python:3.12-slim
COPY --from=deps /install /usr/local
WORKDIR /app
COPY main.py ai_errors.py ./
USER 10001:10001
ENV PYTHONUNBUFFERED=1
CMD ["gunicorn","--bind","0.0.0.0:8080","--workers","1","--threads","2","--timeout","280","main:app"]
