FROM nginx:1.29-alpine

# .dockerignore keeps secrets such as .env out of what is copied here.
COPY . /usr/share/nginx/html
