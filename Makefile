.PHONY: build up setup down clear setup-env

build:
	@docker compose build --no-cache --force-rm

up:
	@docker compose up -d

setup:
	@docker exec -it signnow-sample-app composer install --no-dev
	@test -f .env || cp .env.src .env
	@docker exec -it signnow-sample-app php artisan key:generate
	@make setup-env

down:
	@docker compose down -v

clear:
	@docker exec -it signnow-sample-app php artisan cache:clear
	@docker exec -it signnow-sample-app php artisan config:clear
	@docker exec -it signnow-sample-app php artisan route:clear
	@docker exec -it signnow-sample-app php artisan view:clear
	@docker exec -it signnow-sample-app php artisan optimize:clear

setup-env:
	@echo "\nPlease configure your sample application with required information:"; \
	read -p "signNow API host [https://api.signnow.com]: " sn_api_host; \
	read -p "signNow application's basic token: " sn_basic_token; \
	read -p "Your signer's email: " sn_signer_email; \
	read -p "Your login to signNow account: " sn_user; \
	read -p "Your password to signNow account: " sn_password; \
	sn_api_host=$${sn_api_host:-https://api.signnow.com}; \
	set_env() ( \
		umask 077; \
		touch .env && \
		{ grep -v -e "^$$1=" -e "^MAIN_$$1=" .env > .env.tmp || [ $$? -eq 1 ]; } && \
		printf '%s=%s\n' "$$1" "$$2" >> .env.tmp && \
		mv -f .env.tmp .env || { rm -f .env.tmp; exit 1; } \
	); \
	set_env SIGNNOW_API_HOST "$$sn_api_host" && \
	set_env SIGNNOW_API_BASIC_TOKEN "$$sn_basic_token" && \
	set_env SIGNNOW_API_USERNAME "$$sn_user" && \
	set_env SIGNNOW_API_PASSWORD "$$sn_password" && \
	set_env SN_SIGNER_EMAIL "$$sn_signer_email" && \
	echo "Setup completed."
