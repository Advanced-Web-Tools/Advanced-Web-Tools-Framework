<div align="center">

<img width="500" alt="Advanced Web Tools Framework" src="https://github.com/user-attachments/assets/0aff0cb0-4993-446b-b66e-f6d18350cd45" />

### A PHP Framework. A complete CMS. One application ecosystem.

Advanced Web Tools (AWT) is a self-hosted, modular PHP framework with a complete, package-based CMS. Both share the same foundation, allowing independent applications to run together on a single installation.

**Build once. Deploy anywhere with AWT. Never touch the core.**

[Website](https://advancedwebtools.com) · [Download](https://github.com/Advanced-Web-Tools/Advanced-Web-Tools-Framework/releases/latest) · [Documentation](https://github.com/Advanced-Web-Tools/Advanced-Web-Tools-Framework/wiki) · [Marketplace](https://store.advancedwebtools.com) · [Demo](https://demo.advancedwebtools.com)

![PHP](https://img.shields.io/badge/PHP-8.4%2B-777BB4?style=flat-square&logo=php&logoColor=white)
![Architecture](https://img.shields.io/badge/Architecture-Package--based-2563EB?style=flat-square)
![Deployment](https://img.shields.io/badge/Deployment-Self--hosted-2563EB?style=flat-square)
![Database](https://img.shields.io/badge/Database-SQLite%20%7C%20MySQL%20%7C%20PostgreSQL-2563EB?style=flat-square)


</div>

---

> **What can you build with AWT? Try it on a page.**
>
> Open Quill, move a block, and preview your changes. No installation required.
>
> **[Launch the AWT CMS live demo →](https://demo.advancedwebtools.com)**

## Two ways to get started. One shared foundation.

| AWT CMS | AWT Framework |
| --- | --- |
| A ready-to-use content management system with visual page building, themes, user management, and installable applications. | A modular PHP application platform for building, distributing, and connecting independent applications. |
| For website owners, content creators, and designers. | For developers building custom applications and reusable services. |

The CMS is built entirely from installable packages running on the AWT Framework. There is no separate CMS core.

**For users:** This means having a complete CMS, a note-taking app, project management tools, and virtually any other compatible application within a single, unified platform, where applications can work together rather than operate in isolation.

**For developers:** An application can be built once, distributed as an independent package, and installed on any compatible AWT-powered instance. Applications can leverage existing services, communicate with other installed applications, and extend their functionality without modifying the framework core.

---

## Quick Start

AWT requires **PHP 8.4 or newer**.

SQLite is supported out of the box, so you do not need a separate database server to get started.

### Install on web hosting

No terminal, Git, or Composer required.

1. [Download the latest stable release](https://github.com/Advanced-Web-Tools/Advanced-Web-Tools-Framework/releases/latest).
2. Upload and extract the ZIP archive into your website directory, such as `public_html`.
3. Restrict access to your unfinished installation, then open your website in a browser using HTTPS.
4. Follow the installation wizard.

The supplied `.htaccess` configuration handles routing and access restrictions on compatible Apache hosting environments. For Nginx or other environments that do not enforce these rules, use the dedicated public document root configuration in the installation guide.

### Install locally

Download and extract the latest stable release, or clone the repository:

```bash
git clone https://github.com/Advanced-Web-Tools/Advanced-Web-Tools-Framework.git awt
cd awt
```

Start the PHP development server from the framework directory:

```bash
php -S 127.0.0.1:8080 -t public public/index.php
```

Open **http://127.0.0.1:8080** in your browser and follow the installation wizard.

### Choose your installation profile

| Framework | CMS |
| --- | --- |
| A lightweight application foundation. | A ready-to-use content management system. |
| Build and install your own applications. | Build and manage websites visually. |
| Choose only the packages you need. | Required CMS packages are installed automatically. |
| Designed for developers. | Designed for users, designers, and developers. |

Both profiles run on the same framework and can be extended with compatible applications and packages.

> [!IMPORTANT]
> Restrict public access to unfinished installations until setup is complete. The web installer does not require a separate setup password.

For detailed requirements, hosting configurations, CLI installation, and troubleshooting, see the **[Installation Guide](https://github.com/Advanced-Web-Tools/Advanced-Web-Tools-Framework/wiki/Installation-Guide)**.

---

## How it works

AWT provides the runtime, shared infrastructure, and application services. Packages provide the actual functionality.

```mermaid
graph TD
    AWT["AWT Framework"]

    AWT --> CMS["CMS"]
    AWT --> Notes["Notes App"]
    AWT --> Projects["Project Management"]
    AWT --> Custom["Custom Applications"]

    CMS <--> Notes
    Notes <--> Projects
    Projects <--> Custom
    Custom <--> CMS
```

Applications can operate independently while sharing services and communicating through defined integration interfaces. The diagram illustrates possible applications and integrations, not a list of currently available packages.

The CMS itself is built entirely from installable packages. There is no separate CMS core.

---

## Why AWT?

### Build once. Deploy as a package.

Develop your application, bundle it into a ZIP archive, and distribute it to compatible AWT installations.

There is no need to redistribute the entire framework with every application.

### Never touch the core.

AWT follows a micro-kernel approach, keeping application functionality separate from the framework itself.

Applications grow through packages, integrations, and shared services rather than modifications to the core.

### Applications that work together.

Packages can communicate through events, shared objects, services, and defined interfaces.

Developers can extend existing applications, introduce new capabilities, and reuse functionality across the ecosystem.

### Your infrastructure. Your data.

AWT is self-hosted.

Run it on your own computer, shared hosting account, VPS, or dedicated server. You retain control over your applications, data, and infrastructure without relying on a centralized cloud service.

---

## Framework capabilities

| Capability | Description |
| --- | --- |
| Package System | Independently installable applications, services, and extensions. |
| Runtime System | Manage package initialization, execution, and integration. |
| Routing & Middleware | Flexible request handling and lazy-loaded controllers. |
| Database & ORM | Query Builder and object-relational mapping. |
| Database Support | SQLite, MySQL, and PostgreSQL. |
| Migrations | Manage database schema changes. |
| Blade Templates | Server-side HTML rendering. |
| Events | Communication between independently developed packages. |
| Shared Objects | Reusable objects and services across packages. |
| Package Context | Access information about the currently executing package. |
| Virtual File System | Shared filesystem abstractions. |
| Caching | Reuse data and reduce repeated operations. |
| CLI | Framework installation, package management, and maintenance. |

---

## Beyond the framework

The AWT ecosystem includes a fully package-based CMS with capabilities such as:

- Visual page building
- Advanced animations and interactions
- Visual database query building
- Reusable components
- Page and block version control
- Theme management and customization
- User and permission management
- Application and package management

Every capability is provided through packages and can be extended independently.

Explore available packages, applications, and themes on the **[AWT Marketplace](https://store.advancedwebtools.com)**.

---

## Developer Tools

Develop packages in independent projects and deploy them to compatible AWT instances.

| Tool | Description |
| --- | --- |
| [AWT Helper for PhpStorm](https://github.com/Advanced-Web-Tools/AWT-Helper-PhpStorm) | Dedicated package development workflow and IDE integration. |
| AWT CLI | Manage framework installations, packages, routes, and maintenance tasks. |
| [Developer Documentation](https://github.com/Advanced-Web-Tools/Advanced-Web-Tools-Framework/wiki) | Architecture, APIs, runtime concepts, and package development guides. |

### Start building

Explore the [Developer Guide](https://github.com/Advanced-Web-Tools/Advanced-Web-Tools-Framework/wiki/Developer-Guide) to learn how to create your first application package.

---

## Development Roadmap

AWT is actively evolving, with development currently focused on:

- Framework performance and optimization
- Security hardening
- Automated testing
- Package compatibility
- PHP ecosystem interoperability
- Developer experience
- Documentation

The ecosystem is designed to grow through independently developed applications and community contributions.

---

## Community & Resources

| Resource | Link |
| --- | --- |
| Official Website | [advancedwebtools.com](https://advancedwebtools.com) |
| Marketplace | [store.advancedwebtools.com](https://store.advancedwebtools.com) |
| GitHub Organization | [Advanced Web Tools](https://github.com/Advanced-Web-Tools) |
| Documentation | [Developer Wiki](https://github.com/Advanced-Web-Tools/Advanced-Web-Tools-Framework/wiki) |
| Releases | [Download AWT](https://github.com/Advanced-Web-Tools/Advanced-Web-Tools-Framework/releases) |
| Issues & Suggestions | [GitHub Issues](https://github.com/Advanced-Web-Tools/Advanced-Web-Tools-Framework/issues) |
| Instagram | [@advanced_web_tools](https://www.instagram.com/advanced_web_tools/) |
| Threads | [@advanced_web_tools](https://www.threads.net/@advanced_web_tools) |

---

<div align="center">

### One foundation. An ecosystem of applications.

**Build once. Deploy as a package. Never touch the core.**

Part of the [Advanced Web Tools ecosystem](https://github.com/Advanced-Web-Tools)

Created and maintained by [Stefan Crkvenjakov · ElStefanos](https://github.com/ElStefanos)

</div>
