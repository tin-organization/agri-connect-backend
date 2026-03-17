# Project Title: AgriConnect - A Farmer-to-Market Smart Platform

**Team Members:**

- Ifti Bin Islam Mahin | ifti.cse.20220204030@aust.edu
- Azad Ragib Nehal | azad.cse.20220204031@aust.edu
- Arhan Tibro | arhan.cse.20220204033@aust.edu
- Nusrat Jarin Eitu | nusrat.cse.20220204046@aust.edu

- 20220204030 Ifti Bin Islam Mahin |
  frontend : [![wakatime](https://wakatime.com/badge/user/39d763b5-f8e6-493a-a90e-eb3b84fb5534/project/e50c24dd-8081-4c32-b111-0c554ff19863.svg)](https://wakatime.com/badge/user/39d763b5-f8e6-493a-a90e-eb3b84fb5534/project/e50c24dd-8081-4c32-b111-0c554ff19863)
  backend : [![wakatime](https://wakatime.com/badge/user/39d763b5-f8e6-493a-a90e-eb3b84fb5534/project/b571bdec-8f91-4557-9caa-839fe865ddb4.svg)](https://wakatime.com/badge/user/39d763b5-f8e6-493a-a90e-eb3b84fb5534/project/b571bdec-8f91-4557-9caa-839fe865ddb4)  

- 20220204031 Azad Ragib Nehal |
  frontend : [![wakatime](https://wakatime.com/badge/user/c224ef0b-0d4e-4d7a-a415-3b36fd0b5fa9/project/8b5a30aa-eacb-4454-b0fe-51265a15a4ce.svg)](https://wakatime.com/badge/user/c224ef0b-0d4e-4d7a-a415-3b36fd0b5fa9/project/8b5a30aa-eacb-4454-b0fe-51265a15a4ce)
  backend : [![wakatime](https://wakatime.com/badge/user/c224ef0b-0d4e-4d7a-a415-3b36fd0b5fa9/project/e570f568-22e8-47d7-a735-58202d2eb7e7.svg)](https://wakatime.com/badge/user/c224ef0b-0d4e-4d7a-a415-3b36fd0b5fa9/project/e570f568-22e8-47d7-a735-58202d2eb7e7)
  
- 20220204033 Arhan Tibro |
  frontend : [![wakatime](https://wakatime.com/badge/user/223b2895-cb7c-40e8-8fc1-5044ae99e262/project/535e45e8-5f03-4a24-ac7a-eb8ca3ad82fc.svg)](https://wakatime.com/badge/user/223b2895-cb7c-40e8-8fc1-5044ae99e262/project/535e45e8-5f03-4a24-ac7a-eb8ca3ad82fc)
  backend : [![wakatime](https://wakatime.com/badge/user/223b2895-cb7c-40e8-8fc1-5044ae99e262/project/c7a701d0-4bd9-416d-ba4b-926aeaff2074.svg)](https://wakatime.com/badge/user/223b2895-cb7c-40e8-8fc1-5044ae99e262/project/c7a701d0-4bd9-416d-ba4b-926aeaff2074)
  
- 20220204046 Nusrat Jarin Eitu |
  frontend : [![wakatime](https://wakatime.com/badge/user/1d630db6-5c76-48b8-a4bb-ca94cb05103d/project/114082e7-2f52-40ee-9080-e704fc6f120e.svg)](https://wakatime.com/badge/user/1d630db6-5c76-48b8-a4bb-ca94cb05103d/project/114082e7-2f52-40ee-9080-e704fc6f120e)
  backend : [![wakatime](https://wakatime.com/badge/user/1d630db6-5c76-48b8-a4bb-ca94cb05103d/project/c6b7fab3-d34d-4a8d-9498-0ca50e63d32e.svg)](https://wakatime.com/badge/user/1d630db6-5c76-48b8-a4bb-ca94cb05103d/project/c6b7fab3-d34d-4a8d-9498-0ca50e63d32e)

**Project Live Link:**

- https://agri-connect-sooty.vercel.app/

---

## Table of Contents

1. [Project Description](#1-project-description)
2. [Workflow Overview](#2-workflow-overview)
3. [Main Features](#3-main-features)
4. [Technologies Used](#4-technologies-used)
5. [System Architecture](#5-system-architecture)
6. [Setup Guidelines](#6-setup-guidelines)
   - [Backend](#backend)
   - [Frontend](#frontend)
7. [Running the Application](#7-running-the-application)
8. [Deployment Status & Tests](#8-deployment-status--tests)
9. [Contribution Table](#9-contribution-table)
10. [Screenshots](#10-screenshots)
11. [Limitations / Known Issues](#11-limitations--known-issues)

---

## 1. Project Description

AgriConnect aims to bridge the gap between farmers and the marketplace by eliminating exploitative middlemen and enabling direct interaction with both consumers and wholesalers.  
It also leverages AI to offer smart agricultural consultation, empowering farmers to improve their yield, tackle diseases, and stay informed about the market and technological advancements in agriculture.

---

## 2. Workflow Overview

- Users list their crops or equipment for sale.
- Buyers/wholesalers/consumers browse, compare, and purchase directly.
- AI assists farmers by diagnosing crop issues via text input.
- Agri-blog keeps farmers updated with news, trends, and seasonal advice.


---

## 3. Main Features

- AI Crop Issue Detection
- Direct Produce Selling
- Farming Equipment Exchange
- Agri-blog & Market News

---

## 4. Technologies Used

- **Frontend:** React.js
- **Backend:** Laravel
- **Database:** PostgreSQL via Supabase
- **ORM:** Eloquent ORM
- **Containerization:** Docker
- **Project Tracking:** GitHub Projects

---

## 5. System Architecture

![System Architecture](https://imgur.com/6VfYa4T.png)

---

## 6. Setup Guidelines

### Backend

```bash
# Clone the repository
git clone https://github.com/tin-organization/agri-connect-backend.git

# Install dependencies
composer install

# Setup environment variables
cp .env.example .env
# Edit .env as needed

# Run backend server
php artisan serve
```

### Frontend

```bash
# Clone the repository
git clone https://github.com/MoonRise1080/agri-connect-frontend.git
# Install dependencies
npm install

# Setup environment variables
cp .env.example .env
# Edit .env as needed

# Run frontend
npm run dev
```

---

## 7. Running the Application

- Start backend (`php artisan serve`)
- Start frontend (`npm run dev`)
- Access the app via browser at `http://localhost:5173`
- [Deployed Frontend Link](https://agri-connect-sooty.vercel.app/)
- [Deployed Backend Link](https://agri-connect-backend-md6c.onrender.com)

---

## 8. Deployment Status & Tests

| Component | Is Deployed? | Is Dockerized? | Unit Tests Added? | Is AI feature implemented? |
| --------- | ------------ | -------------- | ----------------- | -------------------------- |
| Backend   | Yes          | Yes            | Yes               | Yes                        |
| Frontend  | Yes          | No             | Yes               | Yes                        |

---

## 9. Contribution Table

Distribution:
Example: feature percentage = frontend percentage + backend percentage\
Deploy = 7.5 + 7.5 = 15\
Authentication = 7.5 + 7.5 = 15\
Produce Page = 7.5 + 7.5 = 15\
Equipment Page = 7.5 + 7.5 = 15\
Blog = 7.5 + 7.5 = 15\
AI Consultation = 7.5 + 7.5 = 15\
Profile = 2.5 + 2.5 = 5\
Debug = 5\
Total = 100



| Metric                        | Total | Backend | Frontend | Ifti | Azad | Arhan | Eitu |
| ----------------------------- | ----- | ------- | -------- | ---- | ---- | ----- | ---- |
| Issues Solved                 |   14  |    7    |     7    |  3   |   4  |   4   |  3   |
| WakaTime Contribution (Hours) |  99   |    47   |     52   |  17  |   26 |   35  |  22  |
| Percent Contribution (%)      |   100 |    47.47|     52.53|19.75 | 33.75| 33.75 | 12.75|


---

## 10. Screenshots

- Figma UI Design: [Link](https://www.figma.com/make/NQOyqpoUTy7g4DYGFnFIky/AgriConnect-Farmer-to-Market-Platform?node-id=0-1&p=f&t=rTtDGaSYKnyKkjl5-0&fullscreen=1)

![Home](https://www.imgur.com/Pqo3OA3.png)
![Produce Market](https://imgur.com/hnmPi0r.png)
![AI Consultation](https://imgur.com/oRpBRvh.png)
![Blog](https://imgur.com/5wcmYgr.png)
![Equipment Market](https://imgur.com/Ai0slCu.png)


## 11. Limitations / Known Issues
- Responsiveness is not up to the mark
- Not opnimized for all screens
- In the database all tables are unrestricted. Can be accessed with API
- In the AI Consultation page, top three buttons do not work as intended
- Again in AI Consultation page, images cannot be uploaded even though there is a button
- AI crop diagnosis is limited to common diseases
- Profile page is very basic
- Limited scalability in current deployed version 

