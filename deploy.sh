#!/bin/bash
# ============================================
# PRODUCTION DEPLOYMENT SCRIPT — Fr3on Audit System
# ============================================
# Prerequisites on VPS:
#   1. Docker & Docker Compose v2 installed
#   2. .env.docker exists (copy from .env.docker.example)
#   3. Shared reverse proxy (fr3on-reverse-proxy) & fr3on-proxy-net running
# ============================================

set -e

GREEN='\033[0;32m'
YELLOW='\033[1;33m'
RED='\033[0;31m'
NC='\033[0m'

echo "=========================================="
echo "  Fr3on Audit System — Production Deploy"
echo "=========================================="

if [ ! -f ".env.docker" ]; then
    echo -e "${RED}ERROR: .env.docker file not found!${NC}"
    echo "Run: cp .env.docker.example .env.docker && nano .env.docker"
    exit 1
fi

echo -e "${YELLOW}Ensuring shared Docker network 'fr3on-proxy-net' exists...${NC}"
docker network create fr3on-proxy-net 2>/dev/null || echo "  Network 'fr3on-proxy-net' already exists."

echo -e "${YELLOW}Pulling latest code...${NC}"
git pull origin main 2>/dev/null || echo "  Skipping git pull."

echo -e "${YELLOW}Building and starting production containers...${NC}"
docker compose -f docker-compose.yml -f docker-compose.prod.yml --env-file .env.docker up -d --build

echo ""
echo -e "${GREEN}=========================================="
echo "  Deployment Complete!"
echo "==========================================${NC}"
echo ""
docker compose -f docker-compose.yml -f docker-compose.prod.yml ps
echo ""
echo -e "Configured URL: ${GREEN}$(grep -E '^APP_URL=' .env.docker | cut -d= -f2-)${NC}"
