FROM python:3.13-alpine
COPY soap_api.py /soap_api.py
USER nobody
HEALTHCHECK --interval=15s --timeout=3s --start-period=5s CMD wget -qO- http://127.0.0.1:8080/gesundheit >/dev/null || exit 1
CMD ["sh", "-c", ". /geheim/env && exec python3 -u -I /soap_api.py"]
