FROM python:3.13-alpine
RUN apk add --no-cache openssl
COPY init.py /init.py
ENTRYPOINT ["python3", "-u", "-I", "/init.py"]
