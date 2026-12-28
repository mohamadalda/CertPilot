FROM python:3.13-slim AS collections
RUN apt-get update && apt-get install -y --no-install-recommends git && pip install --no-cache-dir ansible-core==2.18.6
COPY requirements.yml .
RUN ansible-galaxy collection install --no-deps -r requirements.yml -p /collections

FROM python:3.13-slim
RUN apt-get update && apt-get install -y --no-install-recommends openssh-client sshpass tini \
    && rm -rf /var/lib/apt/lists/* && useradd -m -u 10001 executor
WORKDIR /srv
COPY requirements.txt requirements-dev.txt ./
ARG DEV=0
RUN pip install --no-cache-dir -r $( [ "$DEV" = 1 ] && echo requirements-dev.txt || echo requirements.txt )
COPY --from=collections /collections /usr/share/ansible/collections
COPY . .
USER executor
ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1
EXPOSE 8000
ENTRYPOINT ["tini", "--"]
CMD ["uvicorn", "app.main:app", "--host", "0.0.0.0", "--port", "8000", "--no-access-log"]
