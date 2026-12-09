import { useEffect, useMemo, useState } from "react";

type Module =
  | "web"
  | "cli"
  | "recipient"
  | "messenger"
  | "log"
  | "air"
  | "box"
  | "admin"
  | "backoffice";
type RecipientPage = "chat" | "tracking" | "date" | "place" | "authorize" | "rating";
type CliPage =
  | "inicio"
  | "cotizar"
  | "crear"
  | "envios"
  | "detalle"
  | "guia-electronica"
  | "recojo"
  | "pagos"
  | "servicios"
  | "direcciones"
  | "contactos"
  | "perfil";
type MsgPage =
  | "tablero"
  | "ruta"
  | "scanner"
  | "parada"
  | "entrega"
  | "cobro"
  | "carga"
  | "oficina"
  | "guia-manual"
  | "chatcentral"
  | "etiquetas"
  | "recojos"
  | "observar"
  | "mostrador"
  | "despacho-dia"
  | "sin-impresora"
  | "cierre";

const Icon = ({ name, size = 22 }: { name: string; size?: number }) => (
  <span className="material-symbols-rounded icon" style={{ fontSize: size }} aria-hidden="true">
    {name}
  </span>
);

const Logo = ({ compact = false }: { compact?: boolean }) => (
  <div className="logo bcplus-logo">
    <span className="logo-mark">
      <b>BC</b>
      <i>+</i>
    </span>
    {!compact && (
      <span>
        <b>
          BC<span>&PLUS</span>
        </b>
        <small>Courier & Logistics</small>
      </span>
    )}
  </div>
);

const Status = ({ children, tone = "blue" }: { children: React.ReactNode; tone?: string }) => (
  <span className={`status ${tone}`}>{children}</span>
);

const Toast = ({ text, onClose }: { text: string; onClose: () => void }) => (
  <div className="toast">
    <Icon name="check_circle" />
    <span>{text}</span>
    <button onClick={onClose}>
      <Icon name="close" size={18} />
    </button>
  </div>
);

const shipments = [
  {
    id: "BCP-00012389",
    person: "Ana Flores",
    city: "Santa Cruz",
    service: "Express",
    pieces: 1,
    status: "Recojo pendiente",
    tone: "orange",
    date: "Mañana, 08:00–13:00",
    total: "75,00",
  },
  {
    id: "BCP-00012345",
    person: "Ana Flores",
    city: "Santa Cruz",
    service: "Express",
    pieces: 2,
    status: "En camino",
    tone: "orange",
    date: "Hoy, 10:00–12:00",
    total: "150,00",
  },
  {
    id: "BCP-00012377",
    person: "Marco Quispe",
    city: "Cochabamba",
    service: "Express",
    pieces: 1,
    status: "Reprogramado",
    tone: "amber",
    date: "22/11, 14:00–19:00",
    total: "62,00",
  },
  {
    id: "BCP-00012298",
    person: "Lucía Vargas",
    city: "La Paz",
    service: "Estándar",
    pieces: 1,
    status: "En tránsito",
    tone: "blue",
    date: "Mañana",
    total: "45,00",
  },
  {
    id: "BCP-00012184",
    person: "Rodrigo Paz",
    city: "Sucre",
    service: "Express",
    pieces: 3,
    status: "Entregado",
    tone: "green",
    date: "19/11, 16:42",
    total: "128,00",
  },
];

const publicBranches = [
  {
    city: "La Paz",
    name: "Casa Matriz Sopocachi",
    address: "Av. 20 de Octubre 2234, entre Rosendo Gutiérrez y Belisario Salinas",
    phone: "+591 2 244 1080",
    hours: "Lun–Vie 08:00–19:00 · Sáb 09:00–13:00",
    code: "LPZ",
  },
  {
    city: "Santa Cruz",
    name: "Sucursal Equipetrol",
    address: "Av. San Martín 455, Edificio Torre Norte, planta baja",
    phone: "+591 3 336 9042",
    hours: "Lun–Vie 08:00–19:00 · Sáb 09:00–13:00",
    code: "SCZ",
  },
  {
    city: "Cochabamba",
    name: "Sucursal Cala Cala",
    address: "Av. América Oeste 742, frente a Plazuela Cala Cala",
    phone: "+591 4 445 2187",
    hours: "Lun–Vie 08:30–18:30 · Sáb 09:00–13:00",
    code: "CBB",
  },
  {
    city: "El Alto",
    name: "Punto de atención Aeropuerto",
    address: "Av. Héroes del Km 7, Terminal de Carga, módulo 12",
    phone: "+591 2 282 4471",
    hours: "Lun–Sáb 07:30–18:00",
    code: "EAL",
  },
];

function App() {
  const [module, setModule] = useState<Module>("web");
  const [cliPage, setCliPage] = useState<CliPage>("inicio");
  const [msgPage, setMsgPage] = useState<MsgPage>("tablero");
  const [recipientPage, setRecipientPage] = useState<RecipientPage>("chat");
  const [cliEntry, setCliEntry] = useState<"app" | "login">("app");
  const [toast, setToast] = useState("");

  useEffect(() => {
    window.scrollTo({ top: 0, behavior: "auto" });
  }, [module, cliPage, msgPage, recipientPage]);

  const switchModule = (next: Module) => {
    if (next === "cli") setCliEntry("app");
    setModule(next);
    window.scrollTo({ top: 0, behavior: "smooth" });
  };

  const openClientLogin = () => {
    setCliEntry("login");
    setModule("cli");
  };

  return (
    <div className={module === "messenger" ? "messenger-shell" : ""}>
      <div className="demo-switcher">
        <button className={module === "web" ? "active" : ""} onClick={() => switchModule("web")}>
          <Icon name="language" size={18} /> StageWEB
        </button>
        <button className={module === "cli" ? "active" : ""} onClick={() => switchModule("cli")}>
          <Icon name="laptop_mac" size={18} /> StageCLI
        </button>
        <button
          className={module === "recipient" ? "active" : ""}
          onClick={() => switchModule("recipient")}
        >
          <Icon name="chat" size={18} /> Destinatario
        </button>
        <button
          className={module === "messenger" ? "active" : ""}
          onClick={() => switchModule("messenger")}
        >
          <Icon name="smartphone" size={18} /> StageMessenger
        </button>
        <button className={module === "log" ? "active" : ""} onClick={() => switchModule("log")}>
          <Icon name="route" size={18} /> StageLOG
        </button>
        <button className={module === "air" ? "active" : ""} onClick={() => switchModule("air")}>
          <Icon name="flight" size={18} /> StageAIR
        </button>
        <button className={module === "box" ? "active" : ""} onClick={() => switchModule("box")}>
          <Icon name="public" size={18} /> StageBOX
        </button>
        <button
          className={module === "admin" ? "active" : ""}
          onClick={() => switchModule("admin")}
        >
          <Icon name="admin_panel_settings" size={18} /> StageADMIN
        </button>
        <button
          className={module === "backoffice" ? "active" : ""}
          onClick={() => switchModule("backoffice")}
        >
          <Icon name="domain" size={18} /> StageBackOffice
        </button>
        <span className="demo-label">PROTOTIPO INTERACTIVO</span>
      </div>
      {module === "web" && <StageWeb openClientLogin={openClientLogin} notify={setToast} />}
      {module === "cli" && (
        <ClientApp
          key={cliEntry}
          page={cliPage}
          setPage={setCliPage}
          notify={setToast}
          initialAuth={cliEntry === "login"}
        />
      )}
      {module === "recipient" && (
        <RecipientExperience page={recipientPage} setPage={setRecipientPage} notify={setToast} />
      )}
      {module === "messenger" && (
        <MessengerApp page={msgPage} setPage={setMsgPage} notify={setToast} />
      )}
      {module === "log" && <InternalApp key="log" module="log" notify={setToast} />}
      {module === "air" && <InternalApp key="air" module="air" notify={setToast} />}
      {module === "box" && <InternalApp key="box" module="box" notify={setToast} />}
      {module === "admin" && <InternalApp key="admin" module="admin" notify={setToast} />}
      {module === "backoffice" && (
        <InternalApp key="backoffice" module="backoffice" notify={setToast} />
      )}
      {toast && <Toast text={toast} onClose={() => setToast("")} />}
    </div>
  );
}

function StageWeb({
  openClientLogin,
  notify,
}: {
  openClientLogin: () => void;
  notify: (message: string) => void;
}) {
  const [mobileNav, setMobileNav] = useState(false);
  const [trackingCode, setTrackingCode] = useState("BCP-00012345");
  const [trackingVisible, setTrackingVisible] = useState(true);

  const goTo = (id: string) => {
    document.getElementById(id)?.scrollIntoView({ behavior: "smooth", block: "start" });
    setMobileNav(false);
  };

  const track = () => {
    if (!trackingCode.trim()) {
      notify("Ingresa un número de guía para realizar la consulta");
      return;
    }
    setTrackingVisible(true);
  };

  return (
    <div className="stage-web">
      <header className="web-header">
        <button className="web-brand" onClick={() => goTo("web-inicio")} aria-label="Ir al inicio">
          <Logo />
        </button>
        <nav className={mobileNav ? "open" : ""}>
          <button onClick={() => goTo("web-nosotros")}>Quiénes somos</button>
          <button onClick={() => goTo("web-servicios")}>Servicios</button>
          <button onClick={() => goTo("web-sucursales")}>Sucursales</button>
          <button onClick={() => goTo("web-tracking")}>Rastrear envío</button>
          <button onClick={() => goTo("web-contacto")}>Contáctenos</button>
        </nav>
        <div className="web-header-actions">
          <button className="web-track-shortcut" onClick={() => goTo("web-tracking")}>
            <Icon name="location_searching" size={19} /> Rastrear
          </button>
          <button className="web-client-login" onClick={openClientLogin}>
            <Icon name="person" size={19} /> Acceso clientes
          </button>
          <button
            className="web-menu"
            onClick={() => setMobileNav((current) => !current)}
            aria-label="Abrir menú"
          >
            <Icon name={mobileNav ? "close" : "menu"} />
          </button>
        </div>
      </header>

      <main>
        <section className="web-hero" id="web-inicio">
          <div className="web-hero-content">
            <span className="web-kicker">
              <i /> Cobertura nacional · Entregas que conectan
            </span>
            <h1>
              Movemos lo que importa, <em>hasta donde importa.</em>
            </h1>
            <p>
              Logística courier confiable para personas y empresas. Recogemos, transportamos y
              entregamos tus envíos con visibilidad de principio a fin.
            </p>
            <div className="web-hero-actions">
              <button className="web-primary-action" onClick={() => goTo("web-tracking")}>
                Rastrear mi envío <Icon name="arrow_forward" />
              </button>
              <button className="web-secondary-action" onClick={() => goTo("web-servicios")}>
                Conocer servicios
              </button>
            </div>
            <div className="web-trust">
              <span>
                <strong>9</strong>
                <small>ciudades conectadas</small>
              </span>
              <span>
                <strong>98,4%</strong>
                <small>entregas a tiempo</small>
              </span>
              <span>
                <strong>24/7</strong>
                <small>tracking disponible</small>
              </span>
            </div>
          </div>
          <div className="web-hero-visual" aria-label="Red logística nacional">
            <div className="web-route-card">
              <span className="web-live">
                <i /> En ruta ahora
              </span>
              <div className="web-route-line">
                <span>
                  <i />
                  <b>La Paz</b>
                  <small>Origen · 08:15</small>
                </span>
                <div>
                  <Icon name="local_shipping" />
                </div>
                <span>
                  <i />
                  <b>Santa Cruz</b>
                  <small>Entrega estimada · 17:30</small>
                </span>
              </div>
              <div className="web-package-card">
                <span>
                  <Icon name="package_2" />
                </span>
                <div>
                  <small>GUÍA</small>
                  <b className="mono">BCP-00012345</b>
                </div>
                <Status tone="green">En tránsito</Status>
              </div>
            </div>
            <span className="web-orbit orbit-one" />
            <span className="web-orbit orbit-two" />
            <Icon name="flight_takeoff" size={42} />
          </div>
        </section>

        <section className="web-about web-section" id="web-nosotros">
          <div className="web-section-heading">
            <span>QUIÉNES SOMOS</span>
            <h2>Logística boliviana con estándares que cruzan fronteras</h2>
            <p>
              Somos una empresa courier especializada en conectar personas, negocios y ciudades
              mediante una operación trazable, cercana y eficiente.
            </p>
          </div>
          <div className="web-values">
            <article className="web-story">
              <span>Desde 2012</span>
              <h3>Construimos confianza en cada entrega</h3>
              <p>
                Nacimos en La Paz con una ruta y una promesa: cuidar cada envío como propio. Hoy
                coordinamos una red nacional de sucursales, hubs y mensajeros con tecnología
                integrada.
              </p>
              <div>
                <Icon name="verified" />
                <span>
                  <b>Operación certificada</b>
                  <small>Procesos auditables y trazabilidad por pieza</small>
                </span>
              </div>
            </article>
            <article>
              <span className="web-value-icon">
                <Icon name="flag" />
              </span>
              <small>NUESTRA MISIÓN</small>
              <h3>Acercar oportunidades</h3>
              <p>
                Hacer que cada envío llegue de forma simple, segura y puntual, impulsando el
                crecimiento de nuestros clientes en toda Bolivia.
              </p>
            </article>
            <article>
              <span className="web-value-icon orange">
                <Icon name="visibility" />
              </span>
              <small>NUESTRA VISIÓN</small>
              <h3>Ser la red más confiable</h3>
              <p>
                Liderar la logística courier nacional por nuestra cercanía, innovación y capacidad
                de ofrecer información clara en tiempo real.
              </p>
            </article>
          </div>
        </section>

        <section className="web-services web-section" id="web-servicios">
          <div className="web-section-heading light">
            <span>NUESTROS SERVICIOS</span>
            <h2>Una solución para cada tipo de envío</h2>
            <p>
              Servicios configurados y publicados desde StageADMIN para todos nuestros clientes.
            </p>
          </div>
          <div className="web-service-grid">
            {[
              [
                "bolt",
                "Courier Express",
                "Entregas prioritarias entre ciudades principales en 24 horas.",
                "Desde Bs 62",
              ],
              [
                "inventory_2",
                "Courier Estándar",
                "La mejor relación entre tiempo y costo para tus envíos frecuentes.",
                "Desde Bs 38",
              ],
              [
                "schedule",
                "Mismo día",
                "Recojo y entrega urbana durante la misma jornada en zonas habilitadas.",
                "Desde Bs 45",
              ],
              [
                "business_center",
                "Soluciones corporativas",
                "Crédito, recojos programados, usuarios autorizados y reportes.",
                "Plan a medida",
              ],
            ].map(([icon, title, text, price], index) => (
              <article key={title} className={index === 0 ? "featured" : ""}>
                {index === 0 && <span className="web-service-tag">MÁS ELEGIDO</span>}
                <span className="web-service-icon">
                  <Icon name={icon} />
                </span>
                <h3>{title}</h3>
                <p>{text}</p>
                <div>
                  <b>{price}</b>
                  <button onClick={openClientLogin}>
                    Solicitar <Icon name="arrow_forward" size={17} />
                  </button>
                </div>
              </article>
            ))}
          </div>
        </section>

        <section className="web-tracking web-section" id="web-tracking">
          <div className="web-tracking-copy">
            <span className="web-kicker dark">SEGUIMIENTO EN TIEMPO REAL</span>
            <h2>¿Dónde está tu envío?</h2>
            <p>
              Ingresa el número que aparece en tu guía. Consulta el último evento y el avance de la
              entrega sin iniciar sesión.
            </p>
            <div className="web-tracking-input">
              <Icon name="qr_code_scanner" />
              <input
                value={trackingCode}
                onChange={(event) => {
                  setTrackingCode(event.target.value.toUpperCase());
                  setTrackingVisible(false);
                }}
                onKeyDown={(event) => event.key === "Enter" && track()}
                placeholder="Ej. BCP-00012345"
              />
              <button onClick={track}>Rastrear envío</button>
            </div>
            <small>
              <Icon name="lock" size={15} /> Tu consulta es segura y confidencial.
            </small>
          </div>
          <div className={`web-tracking-result ${trackingVisible ? "visible" : ""}`}>
            <div className="web-result-head">
              <span>
                <small>ENVÍO</small>
                <b className="mono">{trackingCode || "BCP-00012345"}</b>
              </span>
              <Status tone="orange">En camino</Status>
            </div>
            <div className="web-delivery-estimate">
              <span>
                <Icon name="local_shipping" />
              </span>
              <div>
                <small>ENTREGA ESTIMADA</small>
                <strong>Hoy, 16:00–18:00</strong>
                <p>Santa Cruz · Equipetrol</p>
              </div>
            </div>
            <div className="web-public-timeline">
              {[
                ["Paquete recibido", "La Paz · Ayer, 16:22", true],
                ["En tránsito a destino", "Ruta LPZ → SCZ · Hoy, 06:14", true],
                ["En distribución", "Próximo evento", false],
                ["Entregado", "Pendiente", false],
              ].map(([title, meta, done]) => (
                <div className={done ? "done" : ""} key={title as string}>
                  <i>{done && <Icon name="check" size={13} />}</i>
                  <span>
                    <b>{title}</b>
                    <small>{meta}</small>
                  </span>
                </div>
              ))}
            </div>
          </div>
        </section>

        <section className="web-branches web-section" id="web-sucursales">
          <div className="web-section-heading">
            <span>SUCURSALES Y PUNTOS DE ATENCIÓN</span>
            <h2>Siempre cerca de ti</h2>
            <p>Direcciones, teléfonos y horarios publicados en línea desde StageADMIN.</p>
            <div className="web-admin-sync">
              <Icon name="sync" size={17} /> Sincronizado con StageADMIN · actualizado hoy, 09:42
            </div>
          </div>
          <div className="web-branch-layout">
            <div className="web-branch-map">
              <span className="map-road road-one" />
              <span className="map-road road-two" />
              {publicBranches.map((branch, index) => (
                <button
                  key={branch.code}
                  className={`map-pin pin-${index + 1}`}
                  title={branch.city}
                >
                  <Icon name="location_on" />
                  <b>{branch.code}</b>
                </button>
              ))}
              <div className="map-caption">
                <Icon name="map" />
                <span>
                  <b>Red BC&Plus</b>
                  <small>4 puntos principales · cobertura nacional</small>
                </span>
              </div>
            </div>
            <div className="web-branch-list">
              {publicBranches.map((branch) => (
                <article key={branch.code}>
                  <span className="branch-code">{branch.code}</span>
                  <div>
                    <small>{branch.city.toUpperCase()}</small>
                    <h3>{branch.name}</h3>
                    <p>
                      <Icon name="location_on" size={17} /> {branch.address}
                    </p>
                    <p>
                      <Icon name="schedule" size={17} /> {branch.hours}
                    </p>
                    <a href={`tel:${branch.phone.replace(/\s/g, "")}`}>
                      <Icon name="phone" size={17} /> {branch.phone}
                    </a>
                  </div>
                </article>
              ))}
            </div>
          </div>
        </section>

        <section className="web-contact web-section" id="web-contacto">
          <div className="web-contact-card">
            <div>
              <span className="web-kicker">HABLEMOS</span>
              <h2>Estamos para ayudarte</h2>
              <p>
                Cuéntanos qué necesitas. Nuestro equipo comercial o de atención responderá a la
                brevedad.
              </p>
              <div className="web-contact-lines">
                <span>
                  <Icon name="call" />
                  <div>
                    <small>LÍNEA NACIONAL</small>
                    <b>800 10 2020</b>
                  </div>
                </span>
                <span>
                  <Icon name="mail" />
                  <div>
                    <small>CORREO</small>
                    <b>contacto@bcplus.bo</b>
                  </div>
                </span>
                <span>
                  <Icon name="chat" />
                  <div>
                    <small>WHATSAPP</small>
                    <b>+591 720 10202</b>
                  </div>
                </span>
              </div>
            </div>
            <form
              onSubmit={(event) => {
                event.preventDefault();
                notify("Mensaje enviado. Te responderemos a la brevedad");
              }}
            >
              <div>
                <label>
                  Nombre y apellido
                  <input placeholder="Tu nombre" required />
                </label>
                <label>
                  Empresa
                  <input placeholder="Opcional" />
                </label>
              </div>
              <div>
                <label>
                  Correo
                  <input type="email" placeholder="nombre@correo.com" required />
                </label>
                <label>
                  Celular
                  <input placeholder="+591" required />
                </label>
              </div>
              <label>
                ¿Cómo podemos ayudarte?
                <select defaultValue="Cotización corporativa">
                  <option>Cotización corporativa</option>
                  <option>Consulta sobre un envío</option>
                  <option>Quiero ser cliente</option>
                  <option>Otro motivo</option>
                </select>
              </label>
              <label>
                Mensaje
                <textarea placeholder="Escribe tu consulta..." rows={4} required />
              </label>
              <button type="submit">
                Enviar mensaje <Icon name="send" size={19} />
              </button>
            </form>
          </div>
        </section>
      </main>

      <footer className="web-footer">
        <div>
          <Logo />
          <p>Entregas que conectan Bolivia.</p>
        </div>
        <div>
          <b>Empresa</b>
          <button onClick={() => goTo("web-nosotros")}>Quiénes somos</button>
          <button onClick={() => goTo("web-sucursales")}>Sucursales</button>
          <button onClick={() => goTo("web-contacto")}>Contáctenos</button>
        </div>
        <div>
          <b>Clientes</b>
          <button onClick={() => goTo("web-tracking")}>Rastrear envío</button>
          <button onClick={openClientLogin}>Ingresar a StageCLI</button>
          <button onClick={openClientLogin}>Crear una cuenta</button>
        </div>
        <div>
          <b>Atención nacional</b>
          <strong>800 10 2020</strong>
          <small>Lun–Vie 08:00–19:00</small>
        </div>
        <p>© 2026 BC&Plus Courier Bolivia · Términos y privacidad</p>
      </footer>
    </div>
  );
}

function RecipientExperience({
  page,
  setPage,
  notify,
}: {
  page: RecipientPage;
  setPage: (page: RecipientPage) => void;
  notify: (message: string) => void;
}) {
  const [verified, setVerified] = useState(false);
  const [saved, setSaved] = useState(false);

  const shell = (content: React.ReactNode, title: string) => (
    <div className="recipient-stage">
      <div className="recipient-phone">
        <header className="recipient-header">
          {page !== "chat" && (
            <button onClick={() => setPage("tracking")}>
              <Icon name="arrow_back" />
            </button>
          )}
          <Logo compact />
          <div>
            <b>{title}</b>
            <small>
              <i /> Enlace seguro · BCP-00012345
            </small>
          </div>
          <button>
            <Icon name="more_vert" />
          </button>
        </header>
        {content}
      </div>
      <aside className="recipient-info">
        <span className="eyebrow">EXPERIENCIA DEL DESTINATARIO</span>
        <h2>Sin app y sin crear una cuenta</h2>
        <p>
          Ana recibe avisos por WhatsApp y abre un enlace personal para seguir o modificar su
          entrega.
        </p>
        <div>
          {[
            ["verified_user", "Enlace privado", "Válido hasta 7 días después de la entrega"],
            ["schedule", "Autogestión con corte", "Cambios disponibles antes de salir a ruta"],
            ["chat", "Confirmación por WhatsApp", "Cada cambio queda notificado y auditado"],
          ].map((item) => (
            <span key={item[1]}>
              <Icon name={item[0]} />
              <b>
                {item[1]}
                <small>{item[2]}</small>
              </b>
            </span>
          ))}
        </div>
      </aside>
    </div>
  );

  if (page === "chat")
    return shell(
      <main className="whatsapp-thread">
        <div className="whatsapp-encryption">
          <Icon name="lock" size={14} /> Los mensajes están protegidos de extremo a extremo
        </div>
        <span className="whatsapp-day">HOY</span>
        <article className="wa-message incoming">
          <p>
            Hola Ana, <b>Carla Rojas</b> te envió un paquete con BC&Plus.
          </p>
          <strong className="mono">BCP-00012345</strong>
          <p>Llega el jueves 21/11.</p>
          <small>09:12 ✓✓</small>
          <div>
            <button onClick={() => setPage("tracking")}>Ver seguimiento</button>
            <button onClick={() => setPage("date")}>Cambiar fecha</button>
            <button onClick={() => setPage("place")}>Cambiar dirección</button>
          </div>
        </article>
        <article className="wa-message incoming">
          <p>
            Tu paquete llega <b>hoy entre 10:00 y 12:00</b>. ¿Estarás?
          </p>
          <small>08:02 ✓✓</small>
          <div>
            <button onClick={() => notify("Respuesta enviada: Sí, estaré")}>Sí, estaré</button>
            <button onClick={() => setPage("date")}>Cambiar fecha</button>
            <button onClick={() => setPage("authorize")}>Entregar a otra persona</button>
          </div>
        </article>
        <article className="wa-message incoming highlighted">
          <p>
            <b>Juan, tu mensajero, está a 2 paradas.</b>
          </p>
          <small>10:18 ✓✓</small>
          <div>
            <button onClick={() => setPage("tracking")}>Ver en el mapa</button>
          </div>
        </article>
        <div className="wa-compose">
          <Icon name="add_circle" />
          <span>Mensaje</span>
          <Icon name="mic" />
        </div>
      </main>,
      "BC&Plus",
    );

  if (page === "tracking")
    return shell(
      <main className="recipient-content">
        <section className="recipient-greeting">
          <div>
            <span>Hola Ana</span>
            <h1>Tu paquete está en camino</h1>
            <p className="mono">BCP-00012345</p>
          </div>
          <Status tone="orange">En camino</Status>
        </section>
        <section className="recipient-eta">
          <small>ENTREGA ESTIMADA</small>
          <strong>Hoy, 10:00–12:00</strong>
          <span>
            <Icon name="schedule" /> Faltan aproximadamente 24 minutos
          </span>
        </section>
        <div className="recipient-live-map">
          <span className="recipient-route-line" />
          <i className="recipient-courier-pin">
            <Icon name="two_wheeler" />
          </i>
          <i className="recipient-home-pin">
            <Icon name="home" />
          </i>
          <div>
            <span className="driver-avatar">JM</span>
            <p>
              <b>Juan Mamani</b>
              <small>Moto 2345-KLM · a 2 paradas</small>
            </p>
            <button>
              <Icon name="call" />
            </button>
            <button>
              <Icon name="chat" />
            </button>
          </div>
        </div>
        <section className="recipient-options">
          <h2>¿No vas a estar?</h2>
          <button onClick={() => setPage("date")}>
            <Icon name="calendar_month" />
            <span>
              <b>Cambiar fecha</b>
              <small>Hasta 5 días hábiles</small>
            </span>
            <Icon name="chevron_right" />
          </button>
          <button onClick={() => setPage("place")}>
            <Icon name="edit_location_alt" />
            <span>
              <b>Cambiar lugar de entrega</b>
              <small>Otra dirección o retiro en sucursal</small>
            </span>
            <Icon name="chevron_right" />
          </button>
          <button onClick={() => setPage("authorize")}>
            <Icon name="person_add" />
            <span>
              <b>Que lo reciba otra persona</b>
              <small>Autoriza con nombre y CI</small>
            </span>
            <Icon name="chevron_right" />
          </button>
        </section>
        <section className="recipient-payment">
          <Icon name="payments" />
          <span>
            <b>Pago contra entrega</b>
            <small>Ten listo efectivo o paga ahora</small>
          </span>
          <strong>Bs 1.200</strong>
          <button>Pagar con QR</button>
        </section>
      </main>,
      "Seguimiento",
    );

  if (page === "date")
    return shell(
      <main className="recipient-content recipient-form-page">
        <span className="eyebrow">CAMBIAR ENTREGA</span>
        <h1>Elige una nueva fecha</h1>
        <p>Puedes cambiarla hasta las 07:30 del día de entrega.</p>
        <div className="recipient-calendar">
          {[
            ["JUE", "21", false],
            ["VIE", "22", true],
            ["SÁB", "23", false],
            ["LUN", "25", false],
            ["MAR", "26", false],
          ].map((day) => (
            <button className={day[2] ? "active" : ""} key={day[1] as string}>
              <small>{day[0]}</small>
              <b>{day[1]}</b>
            </button>
          ))}
        </div>
        <h3>Franja horaria</h3>
        <div className="recipient-slot-options">
          <button className="active">
            <Icon name="wb_sunny" />
            <span>
              <b>Mañana</b>
              <small>08:00–13:00 · Disponible</small>
            </span>
            <Icon name="radio_button_checked" />
          </button>
          <button>
            <Icon name="routine" />
            <span>
              <b>Tarde</b>
              <small>14:00–19:00 · Disponible</small>
            </span>
            <Icon name="radio_button_unchecked" />
          </button>
        </div>
        <button
          className="recipient-primary"
          onClick={() => {
            setSaved(true);
            notify("Nueva fecha confirmada y notificada por WhatsApp");
          }}
        >
          {saved ? "Fecha actualizada" : "Confirmar nueva fecha"}
        </button>
      </main>,
      "Cambiar fecha",
    );

  if (page === "place")
    return shell(
      <main className="recipient-content recipient-form-page">
        <span className="eyebrow">NUEVO LUGAR</span>
        <h1>¿Dónde quieres recibirlo?</h1>
        <div className="recipient-place-tabs">
          <button className="active">
            <Icon name="home_pin" /> Otra dirección
          </button>
          <button>
            <Icon name="store" /> Retirar en sucursal
          </button>
        </div>
        <div className="recipient-map-picker">
          <span>
            <Icon name="location_on" size={36} />
          </span>
          <button>
            <Icon name="my_location" /> Usar mi ubicación
          </button>
        </div>
        <label>
          Dirección
          <input defaultValue="Av. San Martín 455" />
        </label>
        <label>
          Referencia
          <input defaultValue="Edificio Torre Norte, portería" />
        </label>
        <div className="recipient-zone-result">
          <Icon name="check_circle" />
          <span>
            <b>Zona Z07 · Equipetrol</b>
            <small>Esta dirección tiene un recargo de Bs 10,00</small>
          </span>
        </div>
        <button className="recipient-primary" onClick={() => setVerified(true)}>
          {verified ? "Dirección verificada" : "Continuar y verificar"}
        </button>
      </main>,
      "Cambiar lugar",
    );

  if (page === "authorize")
    return shell(
      <main className="recipient-content recipient-form-page">
        <span className="eyebrow">PERSONA AUTORIZADA</span>
        <h1>¿Quién recibirá por ti?</h1>
        <label>
          Nombre completo
          <input defaultValue="Rosa Vaca" />
        </label>
        <label>
          Carnet de identidad
          <input defaultValue="4567890 SC" />
        </label>
        <label>
          Relación
          <select defaultValue="Vecina">
            <option>Familiar</option>
            <option>Vecina</option>
            <option>Portero</option>
            <option>Compañero de trabajo</option>
          </select>
        </label>
        <label>
          Instrucciones
          <textarea rows={4} defaultValue="Tocar el timbre 3B. Rosa estará en portería." />
        </label>
        <button
          className="recipient-primary"
          onClick={() => notify("Persona autorizada registrada y confirmada por WhatsApp")}
        >
          Autorizar y confirmar
        </button>
      </main>,
      "Autorizar persona",
    );

  return shell(
    <main className="recipient-content recipient-rating">
      <span>
        <Icon name="verified" size={48} />
      </span>
      <h1>Entrega completada</h1>
      <p>Recibió Ana Flores hoy a las 10:42.</p>
      <h2>¿Cómo fue tu experiencia?</h2>
      <div>
        {[1, 2, 3, 4, 5].map((star) => (
          <Icon name="star" size={37} key={star} />
        ))}
      </div>
      <div className="rating-chips">
        <button>Puntual</button>
        <button>Amable</button>
        <button>Paquete en buen estado</button>
      </div>
      <textarea rows={4} placeholder="Cuéntanos algo más (opcional)" />
      <button className="recipient-primary">Enviar calificación</button>
    </main>,
    "Calificar entrega",
  );
}

function ClientApp({
  page,
  setPage,
  notify,
  initialAuth = false,
}: {
  page: CliPage;
  setPage: (p: CliPage) => void;
  notify: (s: string) => void;
  initialAuth?: boolean;
}) {
  const [authScreen, setAuthScreen] = useState<"login" | "register" | null>(
    initialAuth ? "login" : null,
  );
  const nav: { id: CliPage; icon: string; label: string }[] = [
    { id: "inicio", icon: "space_dashboard", label: "Inicio" },
    { id: "crear", icon: "add_box", label: "Enviar paquete" },
    { id: "envios", icon: "inventory_2", label: "Mis envíos" },
    { id: "pagos", icon: "receipt_long", label: "Pagos y facturas" },
    { id: "servicios", icon: "add_business", label: "Alta de servicio" },
    { id: "direcciones", icon: "home_pin", label: "Mis direcciones" },
    { id: "contactos", icon: "contacts", label: "Contactos" },
  ];
  const titles: Record<CliPage, string> = {
    inicio: "Inicio",
    cotizar: "Cotizador",
    crear: "Crear un envío",
    envios: "Mis envíos",
    detalle: "Detalle del envío",
    "guia-electronica": "Guía electrónica",
    recojo: "Solicitar recojo",
    pagos: "Pagos y facturas",
    servicios: "Alta de servicio",
    direcciones: "Mis direcciones de envío",
    contactos: "Libreta de contactos",
    perfil: "Mi perfil",
  };

  if (authScreen)
    return (
      <ClientAuth
        view={authScreen}
        setView={setAuthScreen}
        onAccess={() => {
          setAuthScreen(null);
          setPage("inicio");
          notify("Bienvenida a StageCLI");
        }}
      />
    );

  return (
    <div className="client-layout">
      <aside className="client-sidebar">
        <Logo />
        <nav>
          {nav.map((item) => (
            <button
              key={item.id}
              className={page === item.id ? "active" : ""}
              onClick={() => setPage(item.id)}
            >
              <Icon name={item.icon} />
              <span>{item.label}</span>
            </button>
          ))}
        </nav>
        <div className="sidebar-help">
          <span>
            <Icon name="support_agent" />
          </span>
          <div>
            <b>¿Necesitas ayuda?</b>
            <small>Estamos disponibles 24/7</small>
          </div>
          <button>Contactar soporte</button>
        </div>
        <button className="sidebar-logout" onClick={() => setAuthScreen("login")}>
          <Icon name="logout" size={20} />
          <span>Cerrar sesión</span>
        </button>
        <button className="user-card" onClick={() => setPage("perfil")}>
          <span className="avatar">CR</span>
          <span>
            <b>Carla Rojas</b>
            <small>Tienda Kantuta SRL</small>
          </span>
          <Icon name="more_vert" />
        </button>
      </aside>
      <div className="client-main">
        <header className="client-topbar">
          <button className="mobile-logo" onClick={() => setPage("inicio")}>
            <Logo compact />
          </button>
          <div className="global-search">
            <Icon name="search" />
            <input
              placeholder="Buscar por número de guía..."
              onKeyDown={(e) => e.key === "Enter" && setPage("detalle")}
            />
          </div>
          <span className="branch">
            <Icon name="location_on" size={18} /> La Paz <Icon name="expand_more" size={18} />
          </span>
          <button className="icon-button">
            <Icon name="help_outline" />
          </button>
          <button className="icon-button has-dot">
            <Icon name="notifications" />
          </button>
          <span className="top-avatar">CR</span>
        </header>
        <main className="client-content">
          <div className="page-heading">
            <div>
              <span className="eyebrow">STAGECLI</span>
              <h1>{titles[page]}</h1>
            </div>
            {page === "envios" && (
              <button className="btn primary" onClick={() => setPage("crear")}>
                <Icon name="add" /> Nuevo envío
              </button>
            )}
          </div>
          {page === "inicio" && <ClientHome go={setPage} />}
          {page === "cotizar" && <Quote go={setPage} />}
          {page === "crear" && <CreateShipment go={setPage} notify={notify} />}
          {page === "envios" && <Shipments go={setPage} />}
          {page === "detalle" && <ShipmentDetail go={setPage} notify={notify} />}
          {page === "guia-electronica" && <ElectronicGuide notify={notify} />}
          {page === "recojo" && <Pickup go={setPage} notify={notify} />}
          {page === "pagos" && <Payments />}
          {page === "servicios" && <ClientServiceRequest notify={notify} />}
          {page === "direcciones" && <AddressBook go={setPage} notify={notify} />}
          {page === "contactos" && <Contacts go={setPage} />}
          {page === "perfil" && <Profile />}
        </main>
        <nav className="client-bottom-nav">
          {nav
            .filter((item) =>
              ["inicio", "crear", "envios", "pagos", "direcciones"].includes(item.id),
            )
            .map((item) => (
              <button
                key={item.id}
                className={page === item.id ? "active" : ""}
                onClick={() => setPage(item.id)}
              >
                <Icon name={item.icon} />
                <span>{item.id === "crear" ? "Enviar" : item.label.split(" ")[0]}</span>
              </button>
            ))}
        </nav>
      </div>
    </div>
  );
}

function ClientAuth({
  view,
  setView,
  onAccess,
}: {
  view: "login" | "register";
  setView: (view: "login" | "register") => void;
  onAccess: () => void;
}) {
  const [accountType, setAccountType] = useState<"person" | "corporate">("corporate");
  return (
    <div className="client-auth">
      <section className="auth-brand">
        <Logo />
        <div>
          <span className="eyebrow">BC&PLUS COURIER BOLIVIA</span>
          <h1>Tu operación logística, en un solo lugar.</h1>
          <p>Crea envíos, programa recojos y sigue cada pieza en tiempo real.</p>
        </div>
        <div className="auth-benefits">
          <span>
            <Icon name="schedule" />
            <b>Envíos en menos de 2 minutos</b>
          </span>
          <span>
            <Icon name="location_on" />
            <b>Seguimiento de principio a fin</b>
          </span>
          <span>
            <Icon name="corporate_fare" />
            <b>Cuentas personales y corporativas</b>
          </span>
        </div>
      </section>
      <section className="auth-form-wrap">
        <div className="auth-mobile-logo">
          <Logo />
        </div>
        {view === "login" ? (
          <div className="auth-form">
            <span className="eyebrow">ACCESO SEGURO</span>
            <h2>Ingresa a tu cuenta</h2>
            <p>Usa el documento asociado a tu cuenta.</p>
            <div className="auth-account-tabs">
              <button
                className={accountType === "person" ? "active" : ""}
                onClick={() => setAccountType("person")}
              >
                <Icon name="person" /> Persona
              </button>
              <button
                className={accountType === "corporate" ? "active" : ""}
                onClick={() => setAccountType("corporate")}
              >
                <Icon name="business" /> Corporativo
              </button>
            </div>
            <label className="field">
              <span>{accountType === "person" ? "Carnet de identidad" : "NIT de la empresa"}</span>
              <div>
                <Icon name="badge" size={19} />
                <input defaultValue={accountType === "person" ? "6543210 LP" : "1023456027"} />
              </div>
              <small>
                {accountType === "person"
                  ? "El carnet es la llave única del remitente."
                  : "Los usuarios autorizados ingresan bajo el mismo NIT corporativo."}
              </small>
            </label>
            {accountType === "corporate" && (
              <label className="field">
                <span>Usuario o correo corporativo</span>
                <div>
                  <Icon name="alternate_email" size={19} />
                  <input defaultValue="carla@kantuta.bo" />
                </div>
              </label>
            )}
            <label className="field">
              <span>Celular</span>
              <div>
                <Icon name="phone" size={19} />
                <input defaultValue="+591 71234521" />
              </div>
            </label>
            <button className="btn primary large full" onClick={onAccess}>
              Enviar código de acceso <Icon name="arrow_forward" />
            </button>
            <div className="auth-divider">
              <span>o</span>
            </div>
            <button className="auth-register-link" onClick={() => setView("register")}>
              ¿No tienes cuenta? <b>Regístrate</b>
            </button>
          </div>
        ) : (
          <div className="auth-form register">
            <button className="auth-back" onClick={() => setView("login")}>
              <Icon name="arrow_back" /> Volver al ingreso
            </button>
            <span className="eyebrow">NUEVA CUENTA</span>
            <h2>Regístrate en StageCLI</h2>
            <p>Selecciona cómo realizarás tus envíos.</p>
            <div className="auth-account-tabs">
              <button
                className={accountType === "person" ? "active" : ""}
                onClick={() => setAccountType("person")}
              >
                <Icon name="person" /> Persona
              </button>
              <button
                className={accountType === "corporate" ? "active" : ""}
                onClick={() => setAccountType("corporate")}
              >
                <Icon name="business" /> Corporativo
              </button>
            </div>
            {accountType === "person" ? (
              <div className="form-grid auth-grid">
                <Field label="Nombre completo *" value="Marco Quispe" />
                <Field label="Carnet de identidad *" value="6543210 LP" />
                <Field label="Celular *" value="+591 71234567" />
                <Field label="Correo" value="marco@email.com" />
              </div>
            ) : (
              <>
                <div className="corporate-auth-note">
                  <Icon name="key" />
                  <span>
                    <b>El NIT es la llave de la cuenta corporativa</b>
                    <small>Empleados y secretarias serán usuarios autorizados del mismo NIT.</small>
                  </span>
                </div>
                <div className="form-grid auth-grid">
                  <Field label="Razón social *" value="Tienda Kantuta SRL" />
                  <Field label="NIT *" value="1023456027" />
                  <Field label="Nombre del administrador *" value="Carla Rojas" />
                  <Field label="Cargo" value="Administradora" />
                  <Field label="Celular *" value="+591 71234521" />
                  <Field label="Correo corporativo *" value="carla@kantuta.bo" />
                </div>
                <div className="shared-account-info">
                  <span>
                    <Icon name="group" />
                  </span>
                  <div>
                    <b>Una cuenta, varios usuarios</b>
                    <p>
                      Todos los usuarios del NIT comparten direcciones de recojo, destinatarios y la
                      misma cuenta corriente.
                    </p>
                  </div>
                </div>
              </>
            )}
            <label className="auth-terms">
              <input type="checkbox" defaultChecked /> Acepto los términos y el tratamiento de
              datos.
            </label>
            <button className="btn primary large full" onClick={onAccess}>
              Crear cuenta <Icon name="arrow_forward" />
            </button>
          </div>
        )}
      </section>
    </div>
  );
}

function ClientHome({ go }: { go: (p: CliPage) => void }) {
  return (
    <>
      <section className="welcome">
        <div>
          <h2>Buenos días, Carla</h2>
          <p>
            Todo está en orden. Tienes <b>4 envíos activos</b> en este momento.
          </p>
        </div>
        <button className="btn accent large" onClick={() => go("crear")}>
          <Icon name="add_box" /> Enviar un paquete
        </button>
      </section>
      <div className="quick-mobile">
        <button onClick={() => go("cotizar")}>
          <Icon name="calculate" />
          <span>Cotizar</span>
        </button>
        <button onClick={() => go("direcciones")}>
          <Icon name="home_pin" />
          <span>Direcciones</span>
        </button>
        <button onClick={() => go("detalle")}>
          <Icon name="location_searching" />
          <span>Rastrear</span>
        </button>
        <button onClick={() => go("servicios")}>
          <Icon name="add_business" />
          <span>Servicios</span>
        </button>
      </div>
      <section className="kpi-grid">
        <Kpi
          icon="inventory_2"
          label="Envíos activos"
          value="4"
          note="1 pendiente de recojo"
          tone="blue"
        />
        <Kpi
          icon="task_alt"
          label="Entregados este mes"
          value="28"
          note="+12% vs. octubre"
          tone="green"
        />
        <Kpi icon="error" label="Con incidencia" value="1" note="Requiere atención" tone="red" />
        <Kpi
          icon="account_balance_wallet"
          label="Saldo por pagar"
          value="Bs 620"
          note="Vence el 30/11"
          tone="purple"
        />
      </section>
      <div className="home-grid">
        <section className="panel active-shipments">
          <div className="panel-title">
            <div>
              <h2>Envíos activos</h2>
              <p>Sigue tus paquetes en tiempo real</p>
            </div>
            <button className="text-btn" onClick={() => go("envios")}>
              Ver todos <Icon name="arrow_forward" size={18} />
            </button>
          </div>
          {shipments.slice(0, 3).map((s, i) => (
            <button className="shipment-row" key={s.id} onClick={() => go("detalle")}>
              <span className={`package-icon p${i}`}>
                <Icon name="package_2" />
              </span>
              <span className="shipment-main">
                <b className="mono">{s.id}</b>
                <small>
                  {s.person} · {s.city}
                </small>
              </span>
              <span className="shipment-service">
                {s.service}
                <small>
                  {s.pieces} {s.pieces > 1 ? "piezas" : "pieza"}
                </small>
              </span>
              <span>
                <Status tone={s.tone}>{s.status}</Status>
                <small className="date">{s.date}</small>
              </span>
              <Icon name="chevron_right" />
            </button>
          ))}
        </section>
        <aside className="right-stack">
          <section className="panel quick-panel">
            <div className="panel-title">
              <div>
                <h2>Acciones rápidas</h2>
              </div>
            </div>
            <button onClick={() => go("cotizar")}>
              <span>
                <Icon name="calculate" />
              </span>
              <div>
                <b>Cotizar un envío</b>
                <small>Conoce el precio y la fecha</small>
              </div>
              <Icon name="chevron_right" />
            </button>
            <button onClick={() => go("direcciones")}>
              <span>
                <Icon name="home_pin" />
              </span>
              <div>
                <b>Mis direcciones</b>
                <small>Casa, oficina o almacén</small>
              </div>
              <Icon name="chevron_right" />
            </button>
            <button onClick={() => go("detalle")}>
              <span>
                <Icon name="qr_code_scanner" />
              </span>
              <div>
                <b>Rastrear paquete</b>
                <small>Consulta su ubicación</small>
              </div>
              <Icon name="chevron_right" />
            </button>
          </section>
          <section className="credit-card">
            <div>
              <span>Línea de crédito</span>
              <Icon name="account_balance_wallet" />
            </div>
            <h2>Bs 4.380,00</h2>
            <p>Disponible de Bs 5.000,00</p>
            <div className="credit-bar">
              <i />
            </div>
            <small>87% disponible</small>
          </section>
        </aside>
      </div>
    </>
  );
}

function Kpi({
  icon,
  label,
  value,
  note,
  tone,
}: {
  icon: string;
  label: string;
  value: string;
  note: string;
  tone: string;
}) {
  return (
    <article className="kpi">
      <span className={`kpi-icon ${tone}`}>
        <Icon name={icon} />
      </span>
      <div>
        <p>{label}</p>
        <strong>{value}</strong>
        <small className={tone}>{note}</small>
      </div>
    </article>
  );
}

function Quote({ go }: { go: (p: CliPage) => void }) {
  const [calculated, setCalculated] = useState(true);
  const [shipmentType, setShipmentType] = useState("Paquete");
  return (
    <div className="quote-layout">
      <section className="panel form-panel">
        <div className="section-head">
          <span>
            <Icon name="route" />
          </span>
          <div>
            <h2>¿Desde dónde y hacia dónde?</h2>
            <p>Calcula el precio y plazo de entrega.</p>
          </div>
        </div>
        <div className="form-grid">
          <Field label="Origen" value="La Paz" icon="trip_origin" />
          <Field label="Destino" value="Santa Cruz" icon="location_on" />
          <label className="field">
            <span>Tipo de envío</span>
            <select value={shipmentType} onChange={(event) => setShipmentType(event.target.value)}>
              <option>Paquete</option>
              <option>Sobre</option>
              <option>Carga</option>
            </select>
          </label>
          <Field label="Cantidad de piezas" value="1" type="number" />
        </div>
        <h3>{shipmentType === "Sobre" ? "Peso del sobre" : "Medidas y peso"}</h3>
        {shipmentType === "Sobre" ? (
          <div className="envelope-weight">
            <span>
              <Icon name="mail" />
            </span>
            <Field key="quote-envelope-weight" label="Peso (kg)" value="0.3" />
            <p>
              <b>No necesitas ingresar dimensiones.</b>
              <small>Los sobres se tarifan únicamente por peso y destino.</small>
            </p>
          </div>
        ) : (
          <div className="dimensions">
            <Field label="Largo (cm)" value="30" />
            <b>×</b>
            <Field label="Ancho (cm)" value="25" />
            <b>×</b>
            <Field label="Alto (cm)" value="20" />
            <Field label="Peso (kg)" value="3.5" />
          </div>
        )}
        <div className="info-line">
          <Icon name="info" size={20} />
          <span>
            Peso tarifable: <b>{shipmentType === "Sobre" ? "0,3 kg" : "3,5 kg"}</b>.{" "}
            {shipmentType === "Sobre"
              ? "Los sobres no requieren cálculo volumétrico."
              : "Cobramos el mayor entre el peso real y volumétrico."}
          </span>
        </div>
        <button className="btn primary large full" onClick={() => setCalculated(true)}>
          <Icon name="calculate" /> Cotizar envío
        </button>
      </section>
      <section className="results">
        <div className="results-title">
          <div>
            <span className="eyebrow">RESULTADOS</span>
            <h2>Elige cómo enviarlo</h2>
          </div>
          <span>3 servicios disponibles</span>
        </div>
        {calculated &&
          [
            ["Express", "Llega mañana", "Bs 82,00", "bolt", "Más rápido"],
            ["Estándar", "Llega el viernes 22", "Bs 45,00", "local_shipping", "Recomendado"],
            ["Mismo día", "Llega hoy antes de las 19:00", "Bs 120,00", "speed", "Prioritario"],
          ].map((r, i) => (
            <article className={`service-card ${i === 1 ? "recommended" : ""}`} key={r[0]}>
              {i === 1 && <span className="ribbon">MEJOR OPCIÓN</span>}
              <span className={`service-icon s${i}`}>
                <Icon name={r[3]} size={28} />
              </span>
              <div className="service-copy">
                <h3>{r[0]}</h3>
                <p>{r[1]}</p>
                <Status tone={i === 2 ? "purple" : i === 0 ? "orange" : "green"}>{r[4]}</Status>
              </div>
              <div className="service-price">
                <small>Precio total</small>
                <strong>{r[2]}</strong>
                <button
                  className={`btn ${i === 1 ? "primary" : "secondary"}`}
                  onClick={() => go("crear")}
                >
                  Elegir <Icon name="arrow_forward" size={18} />
                </button>
              </div>
            </article>
          ))}
      </section>
    </div>
  );
}

function Field({
  label,
  value,
  icon,
  type = "text",
}: {
  label: string;
  value?: string;
  icon?: string;
  type?: string;
}) {
  return (
    <label className="field">
      <span>{label}</span>
      <div>
        {icon && <Icon name={icon} size={19} />}
        <input type={type} defaultValue={value} />
      </div>
    </label>
  );
}

function CreateShipment({ go, notify }: { go: (p: CliPage) => void; notify: (s: string) => void }) {
  const [step, setStep] = useState(1);
  const [insured, setInsured] = useState(false);
  const [insuredKind, setInsuredKind] = useState<"electronics" | "fragile">("electronics");
  const [pieceType, setPieceType] = useState("Caja");
  const [selectedService, setSelectedService] = useState("Estándar");
  const [pickupAddresses, setPickupAddresses] = useState([
    {
      id: "office",
      name: "Oficina principal",
      address: "Av. Arce 2450, Edif. Illimani, piso 3",
      area: "Sopocachi, La Paz",
      reference: "Recepción de Tienda Kantuta",
      icon: "business",
      primary: true,
    },
    {
      id: "home",
      name: "Casa",
      address: "Calle 14 N.º 820",
      area: "Calacoto, La Paz",
      reference: "Portón negro, timbre 2",
      icon: "home",
      primary: false,
    },
    {
      id: "warehouse",
      name: "Almacén",
      address: "Av. 6 de Marzo 1840, galpón 6",
      area: "El Alto, La Paz",
      reference: "Ingreso por puerta lateral",
      icon: "warehouse",
      primary: false,
    },
  ]);
  const [pickupAddress, setPickupAddress] = useState("office");
  const [showNewAddress, setShowNewAddress] = useState(false);
  const [newAddress, setNewAddress] = useState({
    name: "",
    address: "",
    area: "",
    reference: "",
  });
  const steps = ["Remitente", "Destinatario", "Piezas", "Pago"];
  const saveAddress = () => {
    if (!newAddress.name.trim() || !newAddress.address.trim()) {
      notify("Completa el nombre y la dirección");
      return;
    }
    const id = `address-${pickupAddresses.length + 1}`;
    setPickupAddresses([
      ...pickupAddresses,
      {
        id,
        name: newAddress.name,
        address: newAddress.address,
        area: newAddress.area || "La Paz",
        reference: newAddress.reference || "Sin referencia",
        icon: "location_on",
        primary: false,
      },
    ]);
    setPickupAddress(id);
    setShowNewAddress(false);
    setNewAddress({ name: "", address: "", area: "", reference: "" });
    notify("Dirección guardada y seleccionada");
  };
  const next = () => {
    if (step < 4) setStep(step + 1);
    else {
      notify("Preguía BCP-00012389 confirmada");
      go("recojo");
    }
  };
  return (
    <div className="wizard-wrap">
      <div className="stepper">
        {steps.map((s, i) => (
          <div className={step >= i + 1 ? "active" : ""} key={s}>
            <span>{step > i + 1 ? <Icon name="check" size={18} /> : i + 1}</span>
            <b>{s}</b>
            <small>Paso {i + 1}</small>
          </div>
        ))}
      </div>
      <div className="wizard-grid">
        <section className="panel wizard-panel">
          {step === 1 && (
            <>
              <div className="section-head">
                <span>
                  <Icon name="person_pin_circle" />
                </span>
                <div>
                  <h2>Remitente y dirección de origen</h2>
                  <p>Estos datos se usarán cuando programes el recojo.</p>
                </div>
              </div>
              <h3>Remitente</h3>
              <div className="selected-person">
                <span className="avatar">CR</span>
                <div>
                  <b>Carla Rojas</b>
                  <small>Tienda Kantuta SRL · +591 71234521</small>
                </div>
                <button>Editar</button>
              </div>
              <div className="pickup-address-heading">
                <div>
                  <h3>¿Dónde recogemos el paquete?</h3>
                  <p>Elige una dirección guardada o registra una nueva.</p>
                </div>
                <button className="btn secondary" onClick={() => setShowNewAddress(true)}>
                  <Icon name="add_location_alt" size={19} /> Nueva dirección
                </button>
              </div>
              <div className="pickup-address-grid">
                {pickupAddresses.map((address) => (
                  <button
                    className={`pickup-address-card ${pickupAddress === address.id ? "active" : ""}`}
                    key={address.id}
                    onClick={() => {
                      setPickupAddress(address.id);
                      setShowNewAddress(false);
                    }}
                  >
                    <span className="pickup-address-icon">
                      <Icon name={address.icon} />
                    </span>
                    <span className="pickup-address-copy">
                      <span className="pickup-address-name">
                        <b>{address.name}</b>
                        {address.primary && <small>Predeterminada</small>}
                      </span>
                      <strong>{address.address}</strong>
                      <span>{address.area}</span>
                      <em>{address.reference}</em>
                    </span>
                    <span className="pickup-radio">
                      <Icon
                        name={
                          pickupAddress === address.id
                            ? "radio_button_checked"
                            : "radio_button_unchecked"
                        }
                      />
                    </span>
                  </button>
                ))}
              </div>
              {showNewAddress && (
                <div className="new-address-form">
                  <div className="new-address-title">
                    <span>
                      <Icon name="add_location_alt" />
                    </span>
                    <div>
                      <h3>Guardar nueva dirección</h3>
                      <p>Podrás volver a usarla en tus próximos envíos.</p>
                    </div>
                  </div>
                  <div className="form-grid">
                    <label className="field">
                      <span>Nombre de la dirección</span>
                      <div>
                        <input
                          value={newAddress.name}
                          onChange={(event) =>
                            setNewAddress({ ...newAddress, name: event.target.value })
                          }
                          placeholder="Ej. Sucursal Norte"
                        />
                      </div>
                    </label>
                    <label className="field">
                      <span>Calle y número</span>
                      <div>
                        <input
                          value={newAddress.address}
                          onChange={(event) =>
                            setNewAddress({ ...newAddress, address: event.target.value })
                          }
                          placeholder="Ej. Av. Busch 1250"
                        />
                      </div>
                    </label>
                    <label className="field">
                      <span>Zona y ciudad</span>
                      <div>
                        <input
                          value={newAddress.area}
                          onChange={(event) =>
                            setNewAddress({ ...newAddress, area: event.target.value })
                          }
                          placeholder="Ej. Miraflores, La Paz"
                        />
                      </div>
                    </label>
                    <label className="field">
                      <span>Referencia para el mensajero</span>
                      <div>
                        <input
                          value={newAddress.reference}
                          onChange={(event) =>
                            setNewAddress({ ...newAddress, reference: event.target.value })
                          }
                          placeholder="Ej. Portón azul"
                        />
                      </div>
                    </label>
                  </div>
                  <label className="default-address-check">
                    <input type="checkbox" /> Guardar como mi dirección predeterminada
                  </label>
                  <div className="new-address-actions">
                    <button className="btn tertiary" onClick={() => setShowNewAddress(false)}>
                      Cancelar
                    </button>
                    <button className="btn primary" onClick={saveAddress}>
                      <Icon name="bookmark_add" size={19} /> Guardar y usar
                    </button>
                  </div>
                </div>
              )}
              <div className="preguide-note">
                <Icon name="info" />
                <div>
                  <b>El recojo se programa después</b>
                  <p>
                    Primero completa y confirma la preguía. Luego podrás elegir la fecha y franja de
                    recojo.
                  </p>
                </div>
              </div>
            </>
          )}
          {step === 2 && (
            <>
              <div className="section-head">
                <span>
                  <Icon name="person" />
                </span>
                <div>
                  <h2>Datos del destinatario</h2>
                  <p>Le enviaremos el seguimiento por WhatsApp.</p>
                </div>
              </div>
              <div className="form-grid">
                <Field label="Nombre completo" value="Ana Flores" />
                <Field label="Celular" value="+591 76543298" icon="phone" />
                <Field label="CI (opcional)" value="7845123 SC" />
                <Field label="Correo (opcional)" value="ana.flores@email.com" />
              </div>
              <h3>Dirección de entrega</h3>
              <div className="map-preview">
                <div className="map-roads" />
                <span className="map-pin">
                  <Icon name="location_on" />
                </span>
                <button>
                  <Icon name="my_location" size={18} /> Centrar
                </button>
              </div>
              <div className="form-grid">
                <Field label="Calle y número" value="Calle Los Pinos 245" />
                <Field label="Zona" value="Equipetrol · Z07" />
                <Field label="Referencia" value="Edificio Torre Sol, puerta de vidrio" />
              </div>
            </>
          )}
          {step === 3 && (
            <>
              <div className="section-head">
                <span>
                  <Icon name="package_2" />
                </span>
                <div>
                  <h2>Piezas y servicio</h2>
                  <p>Indica qué estás enviando.</p>
                </div>
              </div>
              <div className="piece-card">
                <div className="piece-head">
                  <span>
                    <Icon name="inventory_2" />
                  </span>
                  <b>Pieza 1</b>
                  <button>
                    <Icon name="content_copy" size={18} /> Duplicar
                  </button>
                </div>
                <div className="package-type-options">
                  {[
                    ["Sobre", "mail"],
                    ["Caja", "inventory_2"],
                    ["Bolsa", "shopping_bag"],
                    ["Tubo", "horizontal_rule"],
                  ].map((type) => (
                    <button
                      className={pieceType === type[0] ? "active" : ""}
                      onClick={() => setPieceType(type[0])}
                      key={type[0]}
                    >
                      <Icon name={type[1]} />
                      <span>{type[0]}</span>
                    </button>
                  ))}
                </div>
                {pieceType === "Sobre" ? (
                  <div className="piece-envelope-row">
                    <div>
                      <Icon name="mail" />
                      <span>
                        <b>Sobre sin dimensiones</b>
                        <small>Solo necesitamos conocer el peso.</small>
                      </span>
                    </div>
                    <Field key="piece-envelope-weight" label="Peso kg" value="0.3" />
                  </div>
                ) : (
                  <div className="dimensions">
                    <Field label="Largo" value="30" />
                    <Field label="Ancho" value="25" />
                    <Field label="Alto" value="20" />
                    <Field label="Peso kg" value="3.5" />
                  </div>
                )}
                <Field label="Contenido" value="Artesanías de cerámica" />
              </div>
              <button className="btn dashed">
                <Icon name="add" /> Agregar otra pieza
              </button>
              <div className="shipment-rating-head">
                <div>
                  <h3>Tarifa y servicio</h3>
                  <p>Precios calculados con origen, destino, pieza y peso ingresados.</p>
                </div>
                <Status tone="green">3 disponibles</Status>
              </div>
              <div className="shipment-service-options">
                {[
                  ["Express", "Llega mañana", "82,00", "bolt", "Más rápido"],
                  ["Estándar", "Llega el viernes 22", "45,00", "local_shipping", "Recomendado"],
                  ["Mismo día", "Llega hoy antes de 19:00", "120,00", "speed", "Prioritario"],
                ].map((service) => (
                  <button
                    className={selectedService === service[0] ? "active" : ""}
                    onClick={() => setSelectedService(service[0])}
                    key={service[0]}
                  >
                    <span>
                      <Icon name={service[3]} />
                    </span>
                    <div>
                      <b>{service[0]}</b>
                      <small>{service[1]}</small>
                      <em>{service[4]}</em>
                    </div>
                    <strong>Bs {service[2]}</strong>
                    <Icon
                      name={
                        selectedService === service[0]
                          ? "radio_button_checked"
                          : "radio_button_unchecked"
                      }
                    />
                  </button>
                ))}
              </div>
              <div className="rate-breakdown">
                <div>
                  <Icon name="calculate" />
                  <span>
                    <b>Tarifa calculada para {pieceType.toLowerCase()}</b>
                    <small>
                      {pieceType === "Sobre"
                        ? "0,3 kg · sin peso volumétrico"
                        : "3,5 kg tarifables · LPZ → SCZ"}
                    </small>
                  </span>
                </div>
                <button>
                  Ver desglose <Icon name="expand_more" size={17} />
                </button>
              </div>

              <div className={`insurance-option ${insured ? "active" : ""}`}>
                <span>
                  <Icon name="verified_user" />
                </span>
                <div>
                  <b>¿Quieres asegurar este envío?</b>
                  <p>Es opcional. La prima se calcula según el tipo y valor del contenido.</p>
                </div>
                <label className="switch">
                  <input
                    type="checkbox"
                    checked={insured}
                    onChange={(event) => setInsured(event.target.checked)}
                  />
                  <i />
                </label>
              </div>
              {insured && (
                <div className="insurance-box">
                  <div className="insurance-title">
                    <Icon name="shield" />
                    <div>
                      <b>Datos para asegurar el contenido</b>
                      <small>Selecciona la categoría que corresponda.</small>
                    </div>
                  </div>
                  <div className="insurance-kind">
                    <button
                      className={insuredKind === "electronics" ? "active" : ""}
                      onClick={() => setInsuredKind("electronics")}
                    >
                      <Icon name="devices" />
                      <span>
                        <b>Celulares o electrónicos</b>
                        <small>Equipos con modelo y número de serie</small>
                      </span>
                      <Icon
                        name={
                          insuredKind === "electronics"
                            ? "radio_button_checked"
                            : "radio_button_unchecked"
                        }
                      />
                    </button>
                    <button
                      className={insuredKind === "fragile" ? "active" : ""}
                      onClick={() => setInsuredKind("fragile")}
                    >
                      <Icon name="fragile" />
                      <span>
                        <b>Otro artículo frágil</b>
                        <small>Contenido no electrónico</small>
                      </span>
                      <Icon
                        name={
                          insuredKind === "fragile"
                            ? "radio_button_checked"
                            : "radio_button_unchecked"
                        }
                      />
                    </button>
                  </div>
                  {insuredKind === "electronics" ? (
                    <div className="insurance-fields">
                      <label className="field">
                        <span>Tipo de equipo *</span>
                        <select defaultValue="Celular">
                          <option>Celular</option>
                          <option>Tablet</option>
                          <option>Computadora portátil</option>
                          <option>Otro electrónico</option>
                        </select>
                      </label>
                      <label className="field">
                        <span>Estado *</span>
                        <select defaultValue="Nuevo">
                          <option>Nuevo</option>
                          <option>Usado</option>
                          <option>Reacondicionado</option>
                        </select>
                      </label>
                      <Field label="Marca y modelo *" value="Samsung Galaxy S24" />
                      <Field label="Serie o IMEI *" value="356789104521847" />
                      <Field label="Cantidad *" value="1" type="number" />
                      <Field label="Valor a asegurar (Bs) *" value="5.000,00" />
                      <div className="insurance-calculation">
                        <span>Prima estimada del seguro</span>
                        <strong>Bs 75,00</strong>
                        <small>1,5 % del valor asegurado</small>
                      </div>
                    </div>
                  ) : (
                    <div className="insurance-fields fragile-fields">
                      <Field label="Descripción del contenido *" value="Artesanía de cerámica" />
                      <Field label="Valor declarado (Bs) *" value="2.000,00" />
                      <label className="field premium-field">
                        <span>Prima del seguro</span>
                        <div>
                          <Icon name="payments" size={18} />
                          <input value="30,00" readOnly />
                        </div>
                        <small>Calculada al 1,5 % del valor declarado.</small>
                      </label>
                    </div>
                  )}
                  <div className="insurance-help">
                    <Icon name="photo_camera" size={19} />
                    El mensajero verificará el contenido y tomará fotografías durante el recojo.
                  </div>
                </div>
              )}
            </>
          )}
          {step === 4 && (
            <>
              <div className="section-head">
                <span>
                  <Icon name="payments" />
                </span>
                <div>
                  <h2>Pago y confirmación</h2>
                  <p>Revisa los datos antes de confirmar.</p>
                </div>
              </div>
              <div className="route-summary">
                <div>
                  <span>LPZ</span>
                  <p>
                    <b>Carla Rojas</b>
                    <small>La Paz</small>
                  </p>
                </div>
                <i>
                  <Icon name="arrow_forward" />
                </i>
                <div>
                  <span>SCZ</span>
                  <p>
                    <b>Ana Flores</b>
                    <small>Santa Cruz</small>
                  </p>
                </div>
              </div>
              <h3>¿Cómo quieres pagar?</h3>
              <div className="payment-options">
                <button className="active">
                  <Icon name="qr_code_2" />
                  <b>QR</b>
                  <small>Pago inmediato</small>
                  <Icon name="check_circle" />
                </button>
                <button>
                  <Icon name="credit_card" />
                  <b>Crédito</b>
                  <small>Bs 4.380 disponible</small>
                </button>
                <button>
                  <Icon name="payments" />
                  <b>Al recojo</b>
                  <small>Efectivo o QR</small>
                </button>
              </div>
              <div className="invoice-line">
                <Icon name="receipt_long" />
                <div>
                  <b>Datos de factura</b>
                  <small>NIT 1023456027 · Tienda Kantuta SRL</small>
                </div>
                <button>Editar</button>
              </div>
            </>
          )}
          <div className="wizard-actions">
            <button
              className="btn tertiary"
              disabled={step === 1}
              onClick={() => setStep(step - 1)}
            >
              <Icon name="arrow_back" /> Atrás
            </button>
            <button className="btn primary large" onClick={next}>
              {step === 4 ? "Confirmar preguía" : "Continuar"}{" "}
              <Icon name={step === 4 ? "check" : "arrow_forward"} />
            </button>
          </div>
        </section>
        <aside className="panel order-summary">
          <h3>Resumen del envío</h3>
          <div className="summary-route">
            <span>LPZ</span>
            <i />
            <span>SCZ</span>
          </div>
          <p>
            <span>1 pieza · 3,5 kg</span>
            <b>
              {selectedService} {insured ? "· Asegurado" : ""}
            </b>
          </p>
          <hr />
          <p>
            <span>Flete</span>
            <b>
              Bs{" "}
              {selectedService === "Estándar"
                ? "35,00"
                : selectedService === "Mismo día"
                  ? "110,00"
                  : "72,00"}
            </b>
          </p>
          {insured && (
            <p>
              <span>Seguro</span>
              <b>Bs 75,00</b>
            </p>
          )}
          <p>
            <span>Combustible</span>
            <b>Bs 10,00</b>
          </p>
          <div className="summary-total">
            <span>Total</span>
            <strong>
              {insured
                ? selectedService === "Estándar"
                  ? "Bs 120,00"
                  : selectedService === "Mismo día"
                    ? "Bs 195,00"
                    : "Bs 157,00"
                : selectedService === "Estándar"
                  ? "Bs 45,00"
                  : selectedService === "Mismo día"
                    ? "Bs 120,00"
                    : "Bs 82,00"}
            </strong>
          </div>
          <small>
            <Icon name="calendar_today" size={16} /> Llega el viernes 22/11
          </small>
        </aside>
      </div>
    </div>
  );
}

function Shipments({ go }: { go: (p: CliPage) => void }) {
  const [filter, setFilter] = useState("Todos");
  const filtered = useMemo(
    () => (filter === "Todos" ? shipments : shipments.filter((s) => s.status === filter)),
    [filter],
  );
  return (
    <section className="panel list-panel">
      <div className="filters">
        <div className="filter-search">
          <Icon name="search" />
          <input placeholder="Buscar guía, destinatario o ciudad" />
        </div>
        <button>
          <Icon name="calendar_today" size={18} /> Últimos 30 días
        </button>
        <button>
          <Icon name="tune" size={18} /> Más filtros
        </button>
        <button>
          <Icon name="download" size={18} /> Exportar
        </button>
      </div>
      <div className="chips">
        {["Todos", "Recojo pendiente", "En camino", "En tránsito", "Entregado", "Reprogramado"].map(
          (f) => (
            <button className={filter === f ? "active" : ""} onClick={() => setFilter(f)} key={f}>
              {f}
            </button>
          ),
        )}
      </div>
      <div className="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Guía</th>
              <th>Destinatario</th>
              <th>Servicio</th>
              <th>Estado</th>
              <th>Fecha estimada</th>
              <th>Total</th>
              <th />
            </tr>
          </thead>
          <tbody>
            {filtered.map((s) => (
              <tr key={s.id} onClick={() => go("detalle")}>
                <td>
                  <b className="mono">{s.id}</b>
                  <small>20/11/2026</small>
                </td>
                <td>
                  <b>{s.person}</b>
                  <small>{s.city}</small>
                </td>
                <td>
                  {s.service}
                  <small>{s.pieces} piezas</small>
                </td>
                <td>
                  <Status tone={s.tone}>{s.status}</Status>
                </td>
                <td>{s.date}</td>
                <td>
                  <b>Bs {s.total}</b>
                </td>
                <td>
                  <Icon name="more_vert" />
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      <div className="mobile-shipment-list">
        {filtered.map((s) => (
          <button key={s.id} onClick={() => go("detalle")}>
            <div>
              <b className="mono">{s.id}</b>
              <Status tone={s.tone}>{s.status}</Status>
            </div>
            <h3>{s.person}</h3>
            <p>
              <Icon name="location_on" size={17} /> {s.city} · {s.service}
            </p>
            <small>
              {s.date}
              <b>Bs {s.total}</b>
            </small>
          </button>
        ))}
      </div>
    </section>
  );
}

function ShipmentDetail({ go, notify }: { go: (p: CliPage) => void; notify: (s: string) => void }) {
  return (
    <div className="detail-grid">
      <section>
        <div className="detail-hero">
          <div>
            <span className="eyebrow">GUÍA</span>
            <h2 className="mono">
              BCP-00012345{" "}
              <button onClick={() => notify("Número de guía copiado")}>
                <Icon name="content_copy" size={19} />
              </button>
            </h2>
            <p>Registrado el 20/11/2026 a las 09:16</p>
          </div>
          <div>
            <Status tone="orange">En camino</Status>
            <b>Llega hoy, 10:00–12:00</b>
          </div>
        </div>
        <div className="live-map">
          <div className="map-roads" />
          <div className="route-line" />
          <span className="stop one">1</span>
          <span className="stop two">2</span>
          <span className="courier-pin">
            <Icon name="two_wheeler" />
          </span>
          <div className="courier-card">
            <span className="avatar">JM</span>
            <div>
              <b>Juan Mamani</b>
              <small>A 2 paradas · Moto 2345-KLM</small>
            </div>
            <button>
              <Icon name="call" />
            </button>
          </div>
        </div>
        <section className="panel timeline-panel">
          <div className="panel-title">
            <div>
              <h2>Historial del envío</h2>
              <p>Actualizado hace 3 minutos</p>
            </div>
          </div>
          {[
            ["two_wheeler", "En camino a tu dirección", "Hoy, 09:48", "orange"],
            ["local_shipping", "Salió a reparto", "Hoy, 08:32", "blue"],
            ["warehouse", "Llegó a la sucursal destino", "Hoy, 06:14", "blue"],
            ["flight_takeoff", "En tránsito por Hub Cochabamba", "20/11, 22:05", "purple"],
            ["inventory_2", "Envío recogido", "20/11, 12:26", "green"],
          ].map((e, i) => (
            <div className={`timeline-item ${i === 0 ? "current" : ""}`} key={e[1]}>
              <span className={e[3]}>
                <Icon name={e[0]} size={19} />
              </span>
              <div>
                <b>{e[1]}</b>
                <small>{e[2]}</small>
              </div>
              {i === 0 && <Status tone="orange">Ahora</Status>}
            </div>
          ))}
        </section>
      </section>
      <aside className="detail-aside">
        <section className="panel">
          <h3>Datos del envío</h3>
          <p>
            <span>Destinataria</span>
            <b>Ana Flores</b>
            <small>+591 76•• ••298</small>
          </p>
          <p>
            <span>Dirección</span>
            <b>Calle Los Pinos 245</b>
            <small>Equipetrol, Santa Cruz</small>
          </p>
          <p>
            <span>Servicio</span>
            <b>Express · Envío asegurado</b>
          </p>
          <p>
            <span>Piezas</span>
            <b>2 piezas · 3,5 kg</b>
          </p>
        </section>
        <section className="panel">
          <h3>Acciones</h3>
          <button className="action-line" onClick={() => notify("Enlace de seguimiento copiado")}>
            <Icon name="share" />
            <span>Compartir seguimiento</span>
            <Icon name="chevron_right" />
          </button>
          <button className="action-line" onClick={() => go("guia-electronica")}>
            <Icon name="description" />
            <span>Ver guía electrónica</span>
            <Icon name="chevron_right" />
          </button>
          <button className="action-line">
            <Icon name="print" />
            <span>Reimprimir etiquetas</span>
            <Icon name="chevron_right" />
          </button>
          <button className="action-line">
            <Icon name="support_agent" />
            <span>Necesito ayuda</span>
            <Icon name="chevron_right" />
          </button>
        </section>
      </aside>
    </div>
  );
}

function ElectronicGuide({ notify }: { notify: (s: string) => void }) {
  return (
    <div className="electronic-guide-layout">
      <section className="guide-print-toolbar panel">
        <div>
          <span>
            <Icon name="description" />
          </span>
          <div>
            <h2>Guía electrónica</h2>
            <p>Formato media carta · 5,5 × 8,5 pulgadas</p>
          </div>
        </div>
        <div>
          <button className="btn secondary" onClick={() => notify("Vista de impresión abierta")}>
            <Icon name="print" /> Imprimir
          </button>
          <button className="btn primary" onClick={() => notify("PDF de la guía descargado")}>
            <Icon name="picture_as_pdf" /> Exportar PDF
          </button>
          <button className="btn whatsapp" onClick={() => notify("Guía compartida por WhatsApp")}>
            <Icon name="chat" /> Compartir por WhatsApp
          </button>
        </div>
      </section>
      <div className="electronic-guide-workspace">
        <article className="half-letter-guide">
          <header>
            <div>
              <span className="guide-logo">BCP</span>
              <p>
                <b>BC&PLUS COURIER BOLIVIA</b>
                <small>NIT 1023456027 · La Paz, Bolivia</small>
              </p>
            </div>
            <div>
              <small>GUÍA ELECTRÓNICA</small>
              <strong className="mono">BCP-00012389</strong>
              <em>Original cliente</em>
            </div>
          </header>
          <div className="guide-route-band">
            <div>
              <small>ORIGEN</small>
              <strong>LPZ</strong>
              <span>La Paz</span>
            </div>
            <i>
              <Icon name="arrow_forward" />
            </i>
            <div>
              <small>DESTINO</small>
              <strong>SCZ</strong>
              <span>Santa Cruz</span>
            </div>
            <div>
              <small>SERVICIO</small>
              <b>ESTÁNDAR</b>
              <span>1 pieza · Sobre</span>
            </div>
          </div>
          <section className="guide-parties">
            <div>
              <h3>REMITENTE</h3>
              <b>Tienda Kantuta SRL</b>
              <p>Carla Rojas · NIT 1023456027</p>
              <p>Av. Arce 2450, Sopocachi, La Paz</p>
              <p>+591 71234521</p>
            </div>
            <div>
              <h3>DESTINATARIA</h3>
              <b>Ana Flores</b>
              <p>CI 7845123 SC · +591 76543298</p>
              <p>Calle Los Pinos 245, Equipetrol</p>
              <p>Edificio Torre Sol, puerta de vidrio</p>
            </div>
          </section>
          <section className="guide-shipment-data">
            <p>
              <span>Contenido declarado</span>
              <b>Documentos comerciales</b>
            </p>
            <p>
              <span>Peso</span>
              <b>0,30 kg</b>
            </p>
            <p>
              <span>Peso tarifable</span>
              <b>0,30 kg</b>
            </p>
            <p>
              <span>Valor declarado</span>
              <b>Bs 0,00</b>
            </p>
            <p>
              <span>Forma de pago</span>
              <b>Crédito corporativo</b>
            </p>
            <p>
              <span>Total</span>
              <b>Bs 45,00</b>
            </p>
          </section>
          <section className="guide-codes">
            <div className="fake-barcode">
              <i />
              <i />
              <i />
              <i />
              <i />
              <i />
              <i />
              <i />
              <i />
              <i />
              <i />
              <i />
            </div>
            <b className="mono">BCP-00012389-1/1</b>
            <div className="guide-qr">
              <Icon name="qr_code_2" size={78} />
            </div>
          </section>
          <section className="guide-terms">
            <b>DECLARACIÓN DEL REMITENTE</b>
            <p>
              Declaro que el contenido descrito es correcto, no contiene materiales prohibidos y
              acepto las condiciones del servicio publicadas por BC&Plus Courier Bolivia.
            </p>
            <div>
              <span>Firma del remitente</span>
              <span>Firma y sello de recepción</span>
            </div>
          </section>
          <footer>
            <span>Emitida el 21/11/2026 · 10:54</span>
            <span>Documento electrónico verificable mediante QR</span>
            <b>Página 1 de 1</b>
          </footer>
        </article>
        <aside className="guide-print-info">
          <div>
            <Icon name="straighten" />
            <span>
              <b>Media carta</b>
              <small>5,5 × 8,5 pulgadas · vertical</small>
            </span>
          </div>
          <div>
            <Icon name="verified" />
            <span>
              <b>Documento verificable</b>
              <small>El QR abre la consulta pública de la guía.</small>
            </span>
          </div>
          <div>
            <Icon name="share" />
            <span>
              <b>Listo para compartir</b>
              <small>El PDF conserva el formato y la calidad de impresión.</small>
            </span>
          </div>
          <hr />
          <h3>Opciones del PDF</h3>
          <label>
            <input type="checkbox" defaultChecked /> Incluir condiciones del servicio
          </label>
          <label>
            <input type="checkbox" defaultChecked /> Incluir código QR de seguimiento
          </label>
          <label>
            <input type="checkbox" /> Incluir copia adicional
          </label>
        </aside>
      </div>
    </div>
  );
}

function Pickup({ go, notify }: { go: (p: CliPage) => void; notify: (s: string) => void }) {
  const [done, setDone] = useState(false);
  if (done)
    return (
      <div className="success-state">
        <span>
          <Icon name="check" size={42} />
        </span>
        <h2>Recojo programado</h2>
        <p>Tu envío comenzó en estado Recojo. Pasaremos mañana entre 08:00 y 13:00.</p>
        <div className="pickup-success-actions">
          <button className="btn secondary" onClick={() => setDone(false)}>
            Ver solicitud
          </button>
          <button className="btn primary" onClick={() => go("guia-electronica")}>
            <Icon name="description" /> Ver guía electrónica
          </button>
        </div>
      </div>
    );
  return (
    <div className="two-column">
      <section className="panel form-panel">
        <div className="section-head">
          <span>
            <Icon name="local_shipping" />
          </span>
          <div>
            <h2>Preguía confirmada</h2>
            <p>Ahora programa el recojo para comenzar el envío.</p>
          </div>
        </div>
        <div className="pickup-flow-steps">
          <span className="done">
            <Icon name="check" size={17} /> Preguía confirmada
          </span>
          <i />
          <span className="active">
            <b>2</b> Programar recojo
          </span>
        </div>
        <label className="check-row pickup-preguide">
          <input type="checkbox" defaultChecked />
          <span>
            <b className="mono">BCP-00012389</b>
            <small>Ana Flores · 1 pieza · Express</small>
          </span>
          <Status tone="orange">Recojo pendiente</Status>
        </label>
        <h3>¿Dónde y cuándo?</h3>
        <div className="select-card active">
          <Icon name="home_pin" />
          <div>
            <b>Oficina principal</b>
            <p>Av. Arce 2450, Sopocachi, La Paz</p>
          </div>
          <Icon name="check_circle" />
        </div>
        <div className="form-grid">
          <Field label="Fecha" value="21/11/2026" icon="calendar_today" />
          <label className="field">
            <span>Franja</span>
            <select>
              <option>Mañana · 08:00–13:00</option>
            </select>
          </label>
        </div>
        <button
          className="btn primary large full"
          onClick={() => {
            setDone(true);
            notify("Recojo programado. El envío inicia en estado Recojo");
          }}
        >
          Solicitar recojo <Icon name="arrow_forward" />
        </button>
      </section>
      <aside className="pickup-note">
        <Icon name="info" />
        <div>
          <b>Antes de que llegue el mensajero</b>
          <p>
            Ten tus paquetes cerrados y etiquetados. Si no tienes impresora, él puede llevar las
            etiquetas.
          </p>
        </div>
      </aside>
    </div>
  );
}

function Payments() {
  const [selectedInvoice, setSelectedInvoice] = useState("1842");
  return (
    <>
      <section className="kpi-grid payment-kpis">
        <Kpi
          icon="account_balance_wallet"
          label="Saldo actual"
          value="Bs 620"
          note="3 movimientos"
          tone="blue"
        />
        <Kpi
          icon="event_busy"
          label="Saldo vencido"
          value="Bs 0"
          note="Cuenta al día"
          tone="green"
        />
        <Kpi
          icon="credit_score"
          label="Crédito disponible"
          value="Bs 4.380"
          note="de Bs 5.000"
          tone="purple"
        />
      </section>
      <div className="client-invoice-layout">
        <section className="panel list-panel">
          <div className="panel-title">
            <div>
              <h2>Facturas electrónicas</h2>
              <p>Documentos emitidos a nombre del NIT 1023456027</p>
            </div>
            <button className="btn secondary">
              <Icon name="search" /> Consultar por CUF
            </button>
          </div>
          <div className="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Fecha</th>
                  <th>Número</th>
                  <th>Guía / corte</th>
                  <th>Estado</th>
                  <th>Monto</th>
                </tr>
              </thead>
              <tbody>
                {[
                  ["20/11/2026", "1842", "BCP-00012345", "Emitida", "Bs 150,00"],
                  ["17/11/2026", "1798", "Corte NOV-02", "Emitida", "Bs 970,00"],
                  ["03/11/2026", "1654", "Corte NOV-01", "Anulada", "Bs 840,00"],
                ].map((r) => (
                  <tr
                    className={selectedInvoice === r[1] ? "selected" : ""}
                    key={r[1]}
                    onClick={() => setSelectedInvoice(r[1])}
                  >
                    {r.map((c, i) => (
                      <td key={c}>
                        {i === 3 ? (
                          <Status tone={c === "Anulada" ? "red" : "green"}>{c}</Status>
                        ) : i === 4 ? (
                          <b>{c}</b>
                        ) : (
                          c
                        )}
                      </td>
                    ))}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </section>
        <aside className="panel client-invoice-detail">
          <div className="invoice-detail-head">
            <div>
              <span className="eyebrow">FACTURA ELECTRÓNICA</span>
              <h2>N.º {selectedInvoice}</h2>
              <p>Documento tributario emitido por ERPbo</p>
            </div>
            <Status tone={selectedInvoice === "1654" ? "red" : "green"}>
              {selectedInvoice === "1654" ? "Anulada" : "Válida"}
            </Status>
          </div>
          <ElectronicInvoiceDocument compact invoice={selectedInvoice} />
          <div className="invoice-query-actions">
            <button className="btn secondary">
              <Icon name="visibility" /> Ver completa
            </button>
            <button className="btn primary">
              <Icon name="picture_as_pdf" /> Descargar PDF
            </button>
            <button className="btn whatsapp">
              <Icon name="chat" /> WhatsApp
            </button>
          </div>
        </aside>
      </div>
    </>
  );
}

function ElectronicInvoiceDocument({
  compact = false,
  invoice = "1842",
}: {
  compact?: boolean;
  invoice?: string;
}) {
  return (
    <article className={`electronic-invoice-document ${compact ? "compact" : ""}`}>
      <header>
        <div>
          <b>BC&PLUS COURIER BOLIVIA SRL</b>
          <small>Casa matriz · Av. Arce 2450 · La Paz</small>
          <small>NIT 1023456027</small>
        </div>
        <div>
          <b>FACTURA</b>
          <strong>N.º {invoice}</strong>
          <small>Autorización electrónica</small>
        </div>
      </header>
      <section>
        <p>
          <span>Razón social</span>
          <b>TIENDA KANTUTA SRL</b>
        </p>
        <p>
          <span>NIT / CI</span>
          <b>1023456027</b>
        </p>
        <p>
          <span>Fecha de emisión</span>
          <b>20/11/2026 09:18</b>
        </p>
        <p>
          <span>Código cliente</span>
          <b>CLI-00182</b>
        </p>
      </section>
      <table>
        <thead>
          <tr>
            <th>Concepto</th>
            <th>Cant.</th>
            <th>P. unitario</th>
            <th>Subtotal</th>
          </tr>
        </thead>
        <tbody>
          <tr>
            <td>Servicio Express · BCP-00012345</td>
            <td>1</td>
            <td>150,00</td>
            <td>150,00</td>
          </tr>
        </tbody>
      </table>
      <div className="invoice-total">
        <span>Son: Ciento cincuenta 00/100 Bolivianos</span>
        <p>
          <small>SUBTOTAL</small>
          <b>Bs 150,00</b>
          <small>TOTAL</small>
          <strong>Bs 150,00</strong>
        </p>
      </div>
      <footer>
        <Icon name="qr_code_2" size={compact ? 50 : 72} />
        <div>
          <b>CUF</b>
          <small className="mono">A8F2D3E71842B91274CF002198A1</small>
          <p>
            “Esta factura contribuye al desarrollo del país. El uso ilícito será sancionado de
            acuerdo a ley.”
          </p>
        </div>
      </footer>
    </article>
  );
}

type SenderAddress = {
  id: string;
  name: string;
  type: string;
  address: string;
  area: string;
  city: string;
  reference: string;
  contact: string;
  phone: string;
  instructions: string;
  primary: boolean;
  icon: string;
};

const emptySenderAddress: SenderAddress = {
  id: "",
  name: "",
  type: "Oficina",
  address: "",
  area: "",
  city: "La Paz",
  reference: "",
  contact: "",
  phone: "",
  instructions: "",
  primary: false,
  icon: "location_on",
};

function AddressBook({ go, notify }: { go: (p: CliPage) => void; notify: (s: string) => void }) {
  const [addresses, setAddresses] = useState<SenderAddress[]>([
    {
      id: "office",
      name: "Oficina principal",
      type: "Oficina",
      address: "Av. Arce 2450, Edif. Illimani, piso 3",
      area: "Sopocachi",
      city: "La Paz",
      reference: "Recepción de Tienda Kantuta",
      contact: "Carla Rojas",
      phone: "+591 71234521",
      instructions: "Preguntar en recepción por Carla.",
      primary: true,
      icon: "business",
    },
    {
      id: "home",
      name: "Casa",
      type: "Domicilio",
      address: "Calle 14 N.º 820",
      area: "Calacoto",
      city: "La Paz",
      reference: "Portón negro, timbre 2",
      contact: "Carla Rojas",
      phone: "+591 71234521",
      instructions: "Llamar cinco minutos antes de llegar.",
      primary: false,
      icon: "home",
    },
    {
      id: "warehouse",
      name: "Almacén",
      type: "Almacén",
      address: "Av. 6 de Marzo 1840, galpón 6",
      area: "Villa Bolívar",
      city: "El Alto",
      reference: "Ingreso por puerta lateral",
      contact: "Diego Lima",
      phone: "+591 72451860",
      instructions: "Recojos de 08:00 a 16:00. Preguntar por despacho.",
      primary: false,
      icon: "warehouse",
    },
  ]);
  const [form, setForm] = useState<SenderAddress | null>(null);

  const openNew = () => setForm({ ...emptySenderAddress });
  const openEdit = (address: SenderAddress) => setForm({ ...address });
  const updateField = (field: keyof SenderAddress, value: string | boolean) => {
    if (form) setForm({ ...form, [field]: value });
  };
  const save = () => {
    if (!form || !form.name.trim() || !form.address.trim() || !form.contact.trim()) {
      notify("Completa los campos obligatorios");
      return;
    }
    let next = addresses.map((address) =>
      form.primary ? { ...address, primary: false } : address,
    );
    if (form.id) {
      next = next.map((address) => (address.id === form.id ? form : address));
    } else {
      next = [
        ...next,
        {
          ...form,
          id: `sender-address-${Date.now()}`,
          icon:
            form.type === "Domicilio" ? "home" : form.type === "Almacén" ? "warehouse" : "business",
        },
      ];
    }
    setAddresses(next);
    setForm(null);
    notify(form.id ? "Dirección actualizada correctamente" : "Nueva dirección guardada");
  };

  if (form) {
    return (
      <div className="address-editor-layout">
        <section className="panel address-editor">
          <div className="address-editor-head">
            <button className="back-button" onClick={() => setForm(null)}>
              <Icon name="arrow_back" />
            </button>
            <div>
              <span className="eyebrow">{form.id ? "MODIFICACIÓN" : "ALTA"}</span>
              <h2>{form.id ? "Modificar dirección" : "Nueva dirección de envío"}</h2>
              <p>Guarda una ubicación para seleccionarla rápidamente al crear un envío.</p>
            </div>
          </div>

          <div className="address-form-section">
            <div className="address-form-label">
              <span>
                <Icon name="label" />
              </span>
              <div>
                <h3>Identificación</h3>
                <p>Así reconocerás esta dirección en tu listado.</p>
              </div>
            </div>
            <div className="form-grid">
              <label className="field">
                <span>Nombre de la dirección *</span>
                <div>
                  <input
                    value={form.name}
                    onChange={(event) => updateField("name", event.target.value)}
                    placeholder="Ej. Oficina principal"
                  />
                </div>
              </label>
              <label className="field">
                <span>Tipo de ubicación *</span>
                <select
                  value={form.type}
                  onChange={(event) => updateField("type", event.target.value)}
                >
                  <option>Oficina</option>
                  <option>Domicilio</option>
                  <option>Almacén</option>
                  <option>Sucursal</option>
                  <option>Otro</option>
                </select>
              </label>
            </div>
          </div>

          <div className="address-form-section">
            <div className="address-form-label">
              <span>
                <Icon name="map" />
              </span>
              <div>
                <h3>Ubicación</h3>
                <p>Marca el punto exacto para ayudar al mensajero.</p>
              </div>
            </div>
            <div className="address-map">
              <div className="map-roads" />
              <span className="map-pin">
                <Icon name="location_on" size={32} />
              </span>
              <div className="address-map-search">
                <Icon name="search" size={19} />
                <span>{form.address || "Busca una calle o mueve el marcador"}</span>
              </div>
              <button>
                <Icon name="my_location" size={18} /> Usar mi ubicación
              </button>
            </div>
            <div className="form-grid address-location-fields">
              <label className="field full-field">
                <span>Calle, número, edificio o local *</span>
                <div>
                  <input
                    value={form.address}
                    onChange={(event) => updateField("address", event.target.value)}
                    placeholder="Ej. Av. Arce 2450, Edif. Illimani, piso 3"
                  />
                </div>
              </label>
              <label className="field">
                <span>Zona o barrio *</span>
                <div>
                  <input
                    value={form.area}
                    onChange={(event) => updateField("area", event.target.value)}
                    placeholder="Ej. Sopocachi"
                  />
                </div>
              </label>
              <label className="field">
                <span>Ciudad *</span>
                <select
                  value={form.city}
                  onChange={(event) => updateField("city", event.target.value)}
                >
                  <option>La Paz</option>
                  <option>El Alto</option>
                  <option>Cochabamba</option>
                  <option>Santa Cruz</option>
                  <option>Sucre</option>
                </select>
              </label>
              <label className="field full-field">
                <span>Referencia para encontrar el lugar *</span>
                <div>
                  <input
                    value={form.reference}
                    onChange={(event) => updateField("reference", event.target.value)}
                    placeholder="Ej. Portón negro al lado de la farmacia"
                  />
                </div>
              </label>
            </div>
          </div>

          <div className="address-form-section">
            <div className="address-form-label">
              <span>
                <Icon name="contact_phone" />
              </span>
              <div>
                <h3>Contacto para el recojo</h3>
                <p>Persona a quien llamaremos al llegar.</p>
              </div>
            </div>
            <div className="form-grid">
              <label className="field">
                <span>Nombre del contacto *</span>
                <div>
                  <input
                    value={form.contact}
                    onChange={(event) => updateField("contact", event.target.value)}
                    placeholder="Nombre completo"
                  />
                </div>
              </label>
              <label className="field">
                <span>Celular *</span>
                <div>
                  <Icon name="phone" size={18} />
                  <input
                    value={form.phone}
                    onChange={(event) => updateField("phone", event.target.value)}
                    placeholder="+591 7XXXXXXX"
                  />
                </div>
              </label>
              <label className="field full-field">
                <span>Instrucciones adicionales</span>
                <div>
                  <input
                    value={form.instructions}
                    onChange={(event) => updateField("instructions", event.target.value)}
                    placeholder="Horario de atención, puerta de ingreso u otra indicación"
                  />
                </div>
              </label>
            </div>
          </div>

          <label className="primary-address-option">
            <span>
              <input
                type="checkbox"
                checked={form.primary}
                onChange={(event) => updateField("primary", event.target.checked)}
              />
              <i />
            </span>
            <div>
              <b>Usar como dirección predeterminada</b>
              <small>La seleccionaremos automáticamente al crear un nuevo envío.</small>
            </div>
          </label>
          <div className="address-editor-actions">
            <button className="btn tertiary" onClick={() => setForm(null)}>
              Cancelar
            </button>
            <button className="btn primary large" onClick={save}>
              <Icon name="save" /> {form.id ? "Guardar cambios" : "Guardar dirección"}
            </button>
          </div>
        </section>
        <aside className="address-help-card">
          <span>
            <Icon name="location_on" />
          </span>
          <h3>Una ubicación precisa agiliza el recojo</h3>
          <p>
            Coloca el marcador sobre la entrada correcta y agrega una referencia que pueda verse
            desde la calle.
          </p>
          <ul>
            <li>Indica piso, bloque o número de local.</li>
            <li>Agrega un contacto disponible.</li>
            <li>Registra horarios o restricciones de ingreso.</li>
          </ul>
        </aside>
      </div>
    );
  }

  return (
    <section className="panel address-book">
      <div className="address-book-head">
        <div>
          <h2>Direcciones guardadas</h2>
          <p>Administra los lugares desde donde recogemos tus envíos.</p>
        </div>
        <button className="btn primary" onClick={openNew}>
          <Icon name="add_location_alt" /> Nueva dirección
        </button>
      </div>
      <div className="address-book-toolbar">
        <div>
          <Icon name="search" size={19} />
          <input placeholder="Buscar por nombre, zona o ciudad" />
        </div>
        <span>{addresses.length} direcciones guardadas</span>
      </div>
      <div className="saved-address-grid">
        {addresses.map((address) => (
          <article className={address.primary ? "primary" : ""} key={address.id}>
            <div className="saved-address-top">
              <span>
                <Icon name={address.icon} />
              </span>
              <div>
                <h3>{address.name}</h3>
                <small>{address.type}</small>
              </div>
              {address.primary && <Status tone="green">Predeterminada</Status>}
              <button>
                <Icon name="more_vert" />
              </button>
            </div>
            <div className="saved-address-location">
              <Icon name="location_on" size={19} />
              <div>
                <b>{address.address}</b>
                <span>
                  {address.area}, {address.city}
                </span>
                <small>{address.reference}</small>
              </div>
            </div>
            <div className="saved-address-contact">
              <Icon name="person" size={18} />
              <span>
                {address.contact} · {address.phone}
              </span>
            </div>
            <div className="saved-address-footer">
              <button className="btn secondary" onClick={() => openEdit(address)}>
                <Icon name="edit" size={18} /> Modificar
              </button>
              <button className="text-btn" onClick={() => go("crear")}>
                Usar para un envío <Icon name="arrow_forward" size={18} />
              </button>
            </div>
          </article>
        ))}
        <button className="add-address-card" onClick={openNew}>
          <span>
            <Icon name="add_location_alt" size={28} />
          </span>
          <b>Agregar otra dirección</b>
          <small>Casa, oficina, almacén o sucursal</small>
        </button>
      </div>
    </section>
  );
}

function Contacts({ go }: { go: (p: CliPage) => void }) {
  return (
    <section className="panel contacts-panel">
      <div className="panel-title">
        <div>
          <h2>Destinatarios frecuentes</h2>
          <p>Envía más rápido usando datos guardados</p>
        </div>
        <button className="btn primary">
          <Icon name="person_add" /> Nuevo contacto
        </button>
      </div>
      <div className="contact-grid">
        {[
          ["AF", "Ana Flores", "Santa Cruz", "3 envíos"],
          ["MQ", "Marco Quispe", "Cochabamba", "8 envíos"],
          ["LV", "Lucía Vargas", "La Paz", "2 envíos"],
          ["RP", "Rodrigo Paz", "Sucre", "5 envíos"],
        ].map((c, i) => (
          <article key={c[1]}>
            <div>
              <span className={`contact-avatar c${i}`}>{c[0]}</span>
              <button>
                <Icon name="more_vert" />
              </button>
            </div>
            <h3>{c[1]}</h3>
            <p>
              <Icon name="location_on" size={17} />
              {c[2]}
            </p>
            <small>{c[3]} · Último hace 4 días</small>
            <button className="btn secondary full" onClick={() => go("crear")}>
              Enviar paquete
            </button>
          </article>
        ))}
      </div>
    </section>
  );
}

function ClientServiceRequest({ notify }: { notify: (s: string) => void }) {
  const [service, setService] = useState("Mismo día");
  const [submitted, setSubmitted] = useState(false);
  if (submitted)
    return (
      <div className="service-request-success">
        <span>
          <Icon name="hourglass_top" size={42} />
        </span>
        <Status tone="amber">Pendiente de aprobación</Status>
        <h2>Solicitud enviada</h2>
        <p>
          El servicio Mismo día requiere confirmación manual. Te avisaremos por WhatsApp cuando esté
          habilitado para el NIT 1023456027.
        </p>
        <div>
          <span>Solicitud</span>
          <b className="mono">SOL-SRV-00128</b>
          <span>Tiempo estimado</span>
          <b>Hasta 4 horas hábiles</b>
        </div>
        <button className="btn primary" onClick={() => setSubmitted(false)}>
          Ver solicitud
        </button>
      </div>
    );
  return (
    <div className="service-request-layout">
      <section className="panel service-request-form">
        <div className="section-head">
          <span>
            <Icon name="add_business" />
          </span>
          <div>
            <h2>Solicita un nuevo servicio</h2>
            <p>
              La habilitación puede ser automática o requerir revisión según la configuración del
              servicio.
            </p>
          </div>
        </div>
        <div className="corporate-request-owner">
          <span>TK</span>
          <div>
            <small>CUENTA SOLICITANTE</small>
            <b>Tienda Kantuta SRL</b>
            <p>NIT 1023456027 · Cuenta corporativa</p>
          </div>
          <Status tone="green">Verificada</Status>
        </div>
        <h3>¿Qué servicio necesitas?</h3>
        <div className="requested-service-grid">
          {[
            ["Mismo día", "speed", "Entregas urbanas antes de las 19:00", "Manual"],
            ["Carga", "pallet", "Piezas mayores a 70 kg", "Manual"],
            ["Express nacional", "bolt", "Entrega entre ciudades en 24 h", "Automática"],
            ["Contra entrega COD", "payments", "Cobro de mercadería al destinatario", "Manual"],
          ].map((s) => (
            <button
              className={service === s[0] ? "active" : ""}
              onClick={() => setService(s[0])}
              key={s[0]}
            >
              <span>
                <Icon name={s[1]} />
              </span>
              <div>
                <b>{s[0]}</b>
                <p>{s[2]}</p>
                <Status tone={s[3] === "Automática" ? "green" : "amber"}>
                  Confirmación {s[3].toLowerCase()}
                </Status>
              </div>
              <Icon name={service === s[0] ? "radio_button_checked" : "radio_button_unchecked"} />
            </button>
          ))}
        </div>
        <h3>Información de la operación</h3>
        <div className="form-grid">
          <Field label="Volumen estimado mensual *" value="120 envíos" />
          <Field label="Peso promedio por envío *" value="4,5 kg" />
          <label className="field">
            <span>Ciudad de origen principal *</span>
            <select>
              <option>La Paz</option>
              <option>Santa Cruz</option>
            </select>
          </label>
          <label className="field">
            <span>Destinos frecuentes *</span>
            <select>
              <option>Santa Cruz, Cochabamba y Sucre</option>
            </select>
          </label>
          <label className="field full-field">
            <span>Describe cómo usarás el servicio *</span>
            <div>
              <input defaultValue="Entregas de pedidos de nuestra tienda a clientes finales." />
            </div>
          </label>
        </div>
        <label className="auth-terms">
          <input type="checkbox" defaultChecked /> Confirmo que la información corresponde a la
          empresa del NIT 1023456027.
        </label>
        <button
          className="btn primary large"
          onClick={() => {
            setSubmitted(true);
            notify("Solicitud de servicio enviada");
          }}
        >
          Enviar solicitud <Icon name="arrow_forward" />
        </button>
      </section>
      <aside className="service-approval-info">
        <div>
          <Icon name={service === "Express nacional" ? "bolt" : "manage_search"} />
          <h3>{service === "Express nacional" ? "Habilitación automática" : "Revisión manual"}</h3>
          <p>
            {service === "Express nacional"
              ? "El servicio se habilitará al confirmar la solicitud."
              : "Un responsable revisará capacidad, cobertura y condiciones comerciales."}
          </p>
        </div>
        <h3>Proceso de alta</h3>
        {[
          "Envías la solicitud",
          "Validamos datos y cobertura",
          "Habilitamos el servicio para tu NIT",
        ].map((s, i) => (
          <p key={s}>
            <span>{i + 1}</span>
            <b>{s}</b>
          </p>
        ))}
        <small>La regla de confirmación se parametriza por servicio desde StageADMIN.</small>
      </aside>
    </div>
  );
}

function Profile() {
  return (
    <div className="profile-grid">
      <aside className="panel profile-card">
        <span className="profile-avatar">CR</span>
        <h2>Carla Rojas</h2>
        <p>Tienda Kantuta SRL</p>
        <Status tone="green">Cuenta verificada</Status>
        <hr />
        <button className="active">
          <Icon name="person" /> Mi cuenta
        </button>
        <button>
          <Icon name="group" /> Usuarios
        </button>
        <button>
          <Icon name="notifications" /> Notificaciones
        </button>
        <button>
          <Icon name="integration_instructions" /> Integraciones
        </button>
      </aside>
      <section className="panel form-panel">
        <div className="panel-title">
          <div>
            <h2>Cuenta corporativa</h2>
            <p>Todos los usuarios operan bajo el mismo NIT.</p>
          </div>
          <button className="btn secondary">Guardar cambios</button>
        </div>
        <div className="corporate-key-card">
          <span>
            <Icon name="key" />
          </span>
          <div>
            <small>LLAVE DE LA CUENTA</small>
            <strong>NIT 1023456027</strong>
            <p>Tienda Kantuta SRL</p>
          </div>
          <Status tone="green">Corporativo</Status>
        </div>
        <div className="form-grid">
          <Field label="Razón social" value="Tienda Kantuta SRL" />
          <Field label="Administrador" value="Carla Rojas" />
          <Field label="Celular" value="+591 71234521" />
          <Field label="Correo" value="carla@kantuta.bo" />
        </div>
        <h3>Usuarios autorizados del NIT</h3>
        <div className="corporate-users">
          {[
            ["CR", "Carla Rojas", "Administradora", "Compras y facturación"],
            ["LM", "Lucía Mendoza", "Secretaria", "Crear envíos"],
            ["JP", "José Pérez", "Empleado", "Crear envíos"],
          ].map((u) => (
            <div key={u[1]}>
              <span>{u[0]}</span>
              <p>
                <b>{u[1]}</b>
                <small>
                  {u[2]} · {u[3]}
                </small>
              </p>
              <Status tone="green">Activo</Status>
              <button>
                <Icon name="more_vert" />
              </button>
            </div>
          ))}
          <button>
            <Icon name="person_add" /> Invitar usuario
          </button>
        </div>
        <div className="shared-corporate-resources">
          <Icon name="share" />
          <div>
            <b>Recursos compartidos</b>
            <p>
              Los usuarios de este NIT comparten direcciones de envío, direcciones de entrega,
              destinatarios y cuenta corriente.
            </p>
          </div>
        </div>
        <h3>Cuenta corriente del NIT</h3>
        <div className="form-grid">
          <Field label="Línea de crédito" value="Bs 5.000,00" />
          <Field label="Saldo utilizado" value="Bs 620,00" />
        </div>
      </section>
    </div>
  );
}

type InternalModule = "log" | "air" | "box" | "admin" | "backoffice";

const internalMenus = {
  log: [
    ["dashboard", "space_dashboard", "Torre de control"],
    ["exceptions", "warning", "Excepciones"],
    ["pickups", "local_shipping", "Recojos y asignación"],
    ["routes", "route", "Rutas de entrega"],
    ["warehouse", "barcode_scanner", "Lecturas de almacén"],
    ["inventory", "inventory", "Inventarios"],
    ["consolidation", "inventory_2", "Consolidación para entrega"],
    ["dispatch", "departure_board", "Despachos"],
    ["reception", "move_to_inbox", "Recepción"],
    ["reprocess", "call_split", "Reproceso de envíos"],
    ["changes", "published_with_changes", "Cambios destinatario"],
    ["guide", "manage_search", "Buscar guía"],
  ],
  air: [
    ["acceptance", "airline_seat_recline_extra", "Aceptación"],
    ["inspection", "security", "Inspección"],
    ["flights", "flight_takeoff", "Vuelos"],
    ["planning", "view_kanban", "Planificación de carga"],
    ["uld", "pallet", "Armado de ULD"],
    ["air-manifests", "description", "Manifiestos"],
    ["arrivals", "flight_land", "Llegadas y entregas"],
  ],
  box: [
    ["warehouse-receipt", "qr_code_scanner", "Recepción en Miami"],
    ["unidentified", "help_center", "Sin identificar"],
    ["international", "flight", "Embarques"],
    ["box-arrival", "move_to_inbox", "Llegada y entrega"],
    ["interior", "local_shipping", "Envíos al interior"],
    ["lockers", "inventory_2", "Casilleros"],
    ["box-rates", "currency_exchange", "Tarifas y cambio"],
  ],
  admin: [
    ["dashboard", "space_dashboard", "Tablero gerencial"],
    ["company", "apartment", "Empresa y parámetros"],
    ["branches", "hub", "Sucursales y hubs"],
    ["storage", "shelves", "Almacenes y ubicaciones"],
    ["users", "manage_accounts", "Usuarios y roles"],
    ["staff", "badge", "Personal y mensajeros"],
    ["vehicles", "directions_car", "Vehículos y asignación"],
    ["office", "support_agent", "Atención en oficina"],
    ["services", "package_2", "Servicios"],
    ["rates", "table_view", "Tarifarios"],
    ["clients", "groups", "Clientes"],
    ["cash", "point_of_sale", "Caja y arqueos"],
    ["billing", "receipt_long", "Facturación ERPbo"],
    ["notifications", "forum", "WhatsApp y avisos"],
    ["reports", "analytics", "Reportes"],
  ],
  backoffice: [
    ["companies", "domain", "Empresas"],
    ["company-detail", "domain_verification", "Ficha de empresa"],
    ["monitoring", "monitor_heart", "Monitoreo"],
    ["catalogs", "category", "Catálogos globales"],
  ],
} as const;

const internalCopy = {
  log: {
    name: "StageLOG",
    kicker: "OPERACIÓN LOGÍSTICA",
    user: "Patricia Gutiérrez",
    role: "Supervisora · SCZ",
    color: "log",
  },
  air: {
    name: "StageAIR",
    kicker: "CARGA AÉREA DOMÉSTICA",
    user: "Sofía Méndez",
    role: "Agente de carga · VVI",
    color: "air",
  },
  box: {
    name: "StageBOX",
    kicker: "CASILLERO INTERNACIONAL",
    user: "Daniel Pérez",
    role: "Warehouse · Miami",
    color: "box",
  },
  admin: {
    name: "StageADMIN",
    kicker: "ADMINISTRACIÓN",
    user: "María Salinas",
    role: "Administradora",
    color: "admin",
  },
  backoffice: {
    name: "StageBackOffice",
    kicker: "PLATAFORMA STAGE",
    user: "Soporte Stage",
    role: "Administrador global",
    color: "backoffice",
  },
};

function InternalApp({ module, notify }: { module: InternalModule; notify: (s: string) => void }) {
  const menu = internalMenus[module];
  const initialPage =
    module === "backoffice"
      ? "companies"
      : module === "air"
        ? "acceptance"
        : module === "box"
          ? "warehouse-receipt"
          : "dashboard";
  const [page, setPage] = useState<string>(initialPage);
  const [collapsed, setCollapsed] = useState(false);
  const copy = internalCopy[module];
  const current = menu.find((item) => item[0] === page) || menu[0];

  return (
    <div className={`internal-shell ${copy.color} ${collapsed ? "collapsed" : ""}`}>
      <aside className="internal-sidebar">
        <div className="internal-brand">
          <Logo compact={collapsed} />
          {!collapsed && (
            <div>
              <b>{copy.name}</b>
              <small>{copy.kicker}</small>
            </div>
          )}
        </div>
        <div className="internal-tenant">
          <span>{module === "box" ? "UBB" : module === "air" ? "AIR" : "BCP"}</span>
          {!collapsed && (
            <div>
              <b>
                {module === "box"
                  ? "USA Box Bolivia"
                  : module === "air"
                    ? "BC&Plus Carga Aérea"
                    : "BC&Plus Courier Bolivia"}
              </b>
              <small>Empresa activa</small>
            </div>
          )}
          {!collapsed && <Icon name="unfold_more" size={17} />}
        </div>
        <nav>
          {menu.map((item) => (
            <button
              className={page === item[0] ? "active" : ""}
              key={item[0]}
              onClick={() => setPage(item[0])}
              title={item[2]}
            >
              <Icon name={item[1]} size={21} />
              {!collapsed && <span>{item[2]}</span>}
              {!collapsed && item[0] === "exceptions" && <i>6</i>}
            </button>
          ))}
        </nav>
        <button className="collapse-nav" onClick={() => setCollapsed(!collapsed)}>
          <Icon name={collapsed ? "keyboard_double_arrow_right" : "keyboard_double_arrow_left"} />
          {!collapsed && <span>Contraer menú</span>}
        </button>
      </aside>
      <div className="internal-main">
        <header className="internal-topbar">
          <div className="internal-search">
            <Icon name="search" size={20} />
            <input placeholder="Buscar guía, pieza, cliente o manifiesto..." />
            <span>⌘ K</span>
          </div>
          {module !== "backoffice" && (
            <button className="branch-selector">
              <Icon name="location_on" size={18} />
              <span>Santa Cruz Equipetrol</span>
              <Icon name="expand_more" size={18} />
            </button>
          )}
          <button className="icon-button">
            <Icon name="help_outline" />
          </button>
          <button className="icon-button has-dot">
            <Icon name="notifications" />
          </button>
          <div className="internal-user">
            <span>
              {copy.user
                .split(" ")
                .map((word) => word[0])
                .slice(0, 2)
                .join("")}
            </span>
            <div>
              <b>{copy.user}</b>
              <small>{copy.role}</small>
            </div>
          </div>
        </header>
        <main className="internal-content">
          <div className="internal-page-head">
            <div>
              <span className="breadcrumb">
                {copy.name} / {current[2]}
              </span>
              <h1>{current[2]}</h1>
              <p>{getInternalSubtitle(module, page)}</p>
            </div>
            <InternalPageAction module={module} page={page} notify={notify} />
          </div>
          {module === "log" && <LogContent page={page} notify={notify} />}
          {module === "air" && <AirContent page={page} notify={notify} />}
          {module === "box" && <BoxContent page={page} notify={notify} />}
          {module === "admin" && <AdminContent page={page} notify={notify} />}
          {module === "backoffice" && <BackofficeContent page={page} notify={notify} />}
        </main>
      </div>
    </div>
  );
}

function getInternalSubtitle(module: InternalModule, page: string) {
  const subtitles: Record<string, string> = {
    dashboard:
      module === "log"
        ? "Monitorea la operación de hoy en tiempo real."
        : "Indicadores de operación, calidad y resultados comerciales.",
    exceptions: "Detecta y resuelve piezas en riesgo antes de que afecten al cliente.",
    pickups: "Asigna recojos disponibles a los mensajeros más cercanos.",
    routes: "Planifica capacidad, zonas y secuencia de entregas.",
    warehouse: "Registra cada movimiento de las piezas dentro del almacén.",
    inventory: "Cuenta físicamente las piezas y concilia diferencias por ubicación.",
    consolidation:
      "Separa por zona y vehículo la correspondencia que cada mensajero retirará al día siguiente.",
    dispatch: "Administra salidas, contenedores y manifiestos del día.",
    reception:
      "Confirma despachos troncales y minidespachos entregados por mensajeros, en forma teórica o física.",
    reprocess:
      "Desarma guías compuestas incompatibles, reclasifica sus piezas y notifica al cliente.",
    changes: "Revisa solicitudes de fecha, lugar o persona autorizada.",
    guide: "Consulta el historial operativo completo de una guía.",
    acceptance: "Recibe carga, calcula el peso tarifable y emite la AWB doméstica.",
    inspection: "Controla la inspección de seguridad antes de asignar la carga a un vuelo.",
    flights: "Administra itinerarios, capacidad y cierres de carga.",
    planning: "Asigna AWB y sacas de courrier según capacidad, prioridad y vuelo.",
    uld: "Agrupa piezas y sacas en pallets o contenedores con control de peso.",
    "air-manifests": "Emite el manifiesto de vuelo y registra el cierre y despegue.",
    arrivals: "Recibe vuelos y entrega carga al consignatario o al courrier.",
    "warehouse-receipt": "Recibe paquetes en Miami, mide, fotografía y avisa al casillero.",
    unidentified: "Resuelve paquetes sin prealerta o código de casillero.",
    international: "Arma embarques, controla documentos y actualiza el recorrido internacional.",
    "box-arrival": "Recibe, cobra y entrega paquetes liberados de aduana.",
    interior: "Solicita el último tramo a courriers de la red con convenio.",
    lockers: "Administra clientes, códigos BOX y ciudades de entrega.",
    "box-rates": "Configura tarifas en USD, peso cobrable y tipo de cambio diario.",
    company: "Configura identidad, operación e integraciones de la empresa.",
    branches: "Administra oficinas, hubs, almacenes y horarios.",
    storage: "Define almacenes, zonas, estantes y capacidades de almacenamiento.",
    users: "Controla usuarios, dispositivos, roles y permisos.",
    staff: "Gestiona personal, mensajeros, zonas y productividad.",
    vehicles: "Administra capacidad, disponibilidad y asignación de mensajeros a vehículos.",
    office: "Crea guías y entrega correspondencia rápidamente desde el mostrador.",
    services: "Define los servicios disponibles y sus reglas operativas.",
    rates: "Configura precios por origen, destino y rango de peso.",
    clients: "Consulta cuentas, crédito, tarifas y actividad de clientes.",
    cash: "Controla jornadas, efectivo esperado y diferencias de caja.",
    billing: "Supervisa la emisión y conciliación de facturas con ERPbo.",
    notifications: "Gestiona plantillas y resultados de WhatsApp.",
    reports: "Analiza y exporta la información de la operación.",
    companies: "Administra las empresas que operan sobre la plataforma.",
    "company-detail": "Configuración, límites e integraciones del tenant.",
    monitoring: "Estado técnico de servicios, colas y dispositivos.",
    catalogs: "Catálogos maestros compartidos por todas las empresas.",
  };
  return subtitles[page] || "Administra la información y operación del módulo.";
}

function InternalPageAction({
  module,
  page,
  notify,
}: {
  module: InternalModule;
  page: string;
  notify: (s: string) => void;
}) {
  const label =
    page === "dashboard"
      ? "Actualizar datos"
      : page === "companies"
        ? "Nueva empresa"
        : page === "routes"
          ? "Optimizar rutas"
          : page === "warehouse"
            ? "Iniciar sesión de lectura"
            : page === "guide"
              ? "Buscar guía"
              : "Nuevo registro";
  return (
    <button
      className={`btn primary internal-action ${module}`}
      onClick={() => notify(`${label}: acción simulada`)}
    >
      <Icon name={page === "dashboard" ? "refresh" : page === "routes" ? "auto_awesome" : "add"} />
      {label}
    </button>
  );
}

function InternalKpi({
  icon,
  label,
  value,
  change,
  tone = "blue",
}: {
  icon: string;
  label: string;
  value: string;
  change: string;
  tone?: string;
}) {
  return (
    <article className="internal-kpi">
      <div>
        <span className={tone}>
          <Icon name={icon} />
        </span>
        <small>{label}</small>
      </div>
      <strong>{value}</strong>
      <p className={tone}>{change}</p>
    </article>
  );
}

function LogContent({ page, notify }: { page: string; notify: (s: string) => void }) {
  if (page === "dashboard") return <LogDashboard />;
  if (page === "exceptions") return <LogExceptions notify={notify} />;
  if (page === "pickups") return <LogPickups notify={notify} />;
  if (page === "routes") return <LogRoutes notify={notify} />;
  if (page === "warehouse") return <WarehouseReadings notify={notify} />;
  if (page === "inventory") return <WarehouseInventory notify={notify} />;
  if (page === "consolidation") return <DeliveryConsolidation notify={notify} />;
  if (page === "dispatch") return <DispatchManifests notify={notify} />;
  if (page === "reception") return <ReceptionControl notify={notify} />;
  if (page === "reprocess") return <ShipmentReprocessing notify={notify} />;
  if (page === "guide") return <InternalGuide />;
  return <LogOperationalTable page={page} notify={notify} />;
}

function LogDashboard() {
  return (
    <>
      <div className="internal-kpi-grid six">
        <InternalKpi
          icon="local_shipping"
          label="Recojos pendientes"
          value="14"
          change="4 sin asignar"
          tone="orange"
        />
        <InternalKpi
          icon="warehouse"
          label="Piezas en almacén"
          value="286"
          change="+38 desde las 08:00"
        />
        <InternalKpi
          icon="route"
          label="En ruta"
          value="142"
          change="18 mensajeros activos"
          tone="purple"
        />
        <InternalKpi
          icon="task_alt"
          label="Entregadas hoy"
          value="94"
          change="+12% vs. ayer"
          tone="green"
        />
        <InternalKpi
          icon="verified"
          label="Primer intento"
          value="91,4%"
          change="+2,1 puntos"
          tone="green"
        />
        <InternalKpi icon="warning" label="Excepciones" value="6" change="2 críticas" tone="red" />
      </div>
      <div className="control-grid">
        <section className="panel control-map-panel">
          <div className="internal-panel-head">
            <div>
              <h2>Operación en vivo</h2>
              <p>Santa Cruz · actualizado hace 45 segundos</p>
            </div>
            <div className="map-legend">
              <span>
                <i className="green" /> En ruta
              </span>
              <span>
                <i className="orange" /> Detenido
              </span>
              <span>
                <i className="gray" /> Sin señal
              </span>
            </div>
          </div>
          <div className="operations-map">
            <div className="map-roads" />
            <span className="zone z1">Z07 · Equipetrol</span>
            <span className="zone z2">Z03 · Centro</span>
            {[
              ["JM", "38%", "35%", "green"],
              ["LC", "62%", "56%", "green"],
              ["AR", "72%", "28%", "orange"],
              ["MV", "46%", "72%", "green"],
              ["DC", "22%", "62%", "gray"],
            ].map((m) => (
              <button
                className={`courier-marker ${m[3]}`}
                style={{ left: m[1], top: m[2] }}
                key={m[0]}
              >
                <Icon name="two_wheeler" size={18} />
                <span>{m[0]}</span>
              </button>
            ))}
            <div className="map-courier-popup">
              <span className="driver-avatar">JM</span>
              <div>
                <b>Juan Mamani</b>
                <small>Ruta Z07 · 7 de 18 paradas</small>
                <em>GPS hace 45 s</em>
              </div>
              <button>
                <Icon name="call" size={18} />
              </button>
              <button>
                <Icon name="route" size={18} />
              </button>
            </div>
          </div>
        </section>
        <aside className="panel courier-progress">
          <div className="internal-panel-head">
            <div>
              <h2>Mensajeros activos</h2>
              <p>18 conectados</p>
            </div>
            <button>Ver todos</button>
          </div>
          {[
            ["JM", "Juan Mamani", "7 de 18", "39%", "En ruta"],
            ["LC", "Luis Choque", "12 de 16", "75%", "En ruta"],
            ["AR", "Andrés Ríos", "5 de 14", "36%", "Detenido 18 min"],
            ["MV", "María Vaca", "9 de 13", "69%", "En ruta"],
          ].map((c) => (
            <div className="courier-progress-row" key={c[1]}>
              <span>{c[0]}</span>
              <div>
                <b>{c[1]}</b>
                <small>{c[4]}</small>
                <i>
                  <em style={{ width: c[3] }} />
                </i>
              </div>
              <strong>{c[2]}</strong>
            </div>
          ))}
        </aside>
      </div>
      <div className="control-bottom-grid">
        <section className="panel exception-list">
          <div className="internal-panel-head">
            <div>
              <h2>Excepciones recientes</h2>
              <p>Requieren atención operativa</p>
            </div>
            <button>Ver las 6</button>
          </div>
          {[
            [
              "critical",
              "Sin lectura hace 26 h",
              "BCP-00012322-1/1",
              "Hub Cochabamba",
              "Hace 8 min",
            ],
            ["warning", "Riesgo de incumplir SLA", "BCP-00012368-1/2", "Ruta Z03", "Hace 14 min"],
            ["warning", "Cambio no aplicado", "BCP-00012377", "Ruta Z07", "Hace 21 min"],
          ].map((e) => (
            <div className="exception-row" key={e[2]}>
              <i className={e[0]} />
              <div>
                <b>{e[1]}</b>
                <small className="mono">{e[2]}</small>
              </div>
              <span>{e[3]}</span>
              <time>{e[4]}</time>
              <Icon name="chevron_right" />
            </div>
          ))}
        </section>
        <section className="panel departures">
          <div className="internal-panel-head">
            <div>
              <h2>Próximas salidas</h2>
              <p>Transporte troncal</p>
            </div>
          </div>
          {[
            ["CBB", "Cochabamba", "18:00", "01:18", "82%"],
            ["LPZ", "La Paz", "20:30", "03:48", "56%"],
            ["SRE", "Sucre", "22:00", "05:18", "34%"],
          ].map((d) => (
            <div className="departure-row" key={d[0]}>
              <span>{d[0]}</span>
              <div>
                <b>{d[1]} · Bus</b>
                <small>
                  Salida {d[2]} · cierre en {d[3]}
                </small>
                <i>
                  <em style={{ width: d[4] }} />
                </i>
              </div>
              <strong>{d[4]}</strong>
            </div>
          ))}
        </section>
      </div>
    </>
  );
}

function LogExceptions({ notify }: { notify: (s: string) => void }) {
  const [selected, setSelected] = useState(0);
  const rows = [
    ["Crítica", "Sin lectura más de 24 h", "BCP-00012322-1/1", "Hub CBB", "Sin asignar", "26 h"],
    ["Alta", "Faltante en manifiesto", "BCP-00012291-2/2", "SCZ", "Patricia G.", "4 h"],
    ["Media", "Riesgo de SLA", "BCP-00012368-1/2", "En ruta Z03", "Luis Choque", "2 h"],
    ["Media", "Cambio no aplicado", "BCP-00012377", "En ruta Z07", "Juan Mamani", "48 min"],
    [
      "Baja",
      "Lectura fuera de secuencia",
      "BCP-00012248-1/1",
      "Almacén SCZ",
      "María Vaca",
      "32 min",
    ],
  ];
  return (
    <div className="exception-workspace">
      <section className="panel internal-list-panel">
        <div className="internal-filters">
          <div>
            <Icon name="search" size={19} />
            <input placeholder="Buscar guía o pieza" />
          </div>
          <button>
            Severidad <Icon name="expand_more" size={17} />
          </button>
          <button>
            Tipo <Icon name="expand_more" size={17} />
          </button>
          <button>
            Sucursal <Icon name="expand_more" size={17} />
          </button>
          <button>
            <Icon name="filter_list" size={18} /> Más filtros
          </button>
        </div>
        <table className="internal-table">
          <thead>
            <tr>
              <th>Severidad</th>
              <th>Tipo</th>
              <th>Guía / pieza</th>
              <th>Última ubicación</th>
              <th>Responsable</th>
              <th>Antigüedad</th>
            </tr>
          </thead>
          <tbody>
            {rows.map((r, i) => (
              <tr
                className={selected === i ? "selected" : ""}
                key={r[2]}
                onClick={() => setSelected(i)}
              >
                <td>
                  <span className={`severity s${i}`}>{r[0]}</span>
                </td>
                <td>
                  <b>{r[1]}</b>
                </td>
                <td className="mono">{r[2]}</td>
                <td>{r[3]}</td>
                <td>{r[4]}</td>
                <td>
                  <b>{r[5]}</b>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </section>
      <aside className="panel exception-detail">
        <div className="detail-panel-head">
          <div>
            <Status tone="red">Crítica</Status>
            <h2>{rows[selected][1]}</h2>
            <b className="mono">{rows[selected][2]}</b>
          </div>
          <button>
            <Icon name="close" />
          </button>
        </div>
        <div className="exception-rule">
          <Icon name="gavel" />
          <div>
            <b>Regla activada</b>
            <p>Sin una lectura operativa durante más de 24 horas dentro de un hub.</p>
          </div>
        </div>
        <h3>Últimos eventos</h3>
        {[
          ["warehouse", "Llegó al Hub Cochabamba", "20/11 · 06:14"],
          ["qr_code_scanner", "Lectura de ingreso", "20/11 · 06:12"],
          ["local_shipping", "Arribó transporte troncal", "20/11 · 05:48"],
        ].map((e) => (
          <div className="compact-event" key={e[1]}>
            <span>
              <Icon name={e[0]} size={18} />
            </span>
            <div>
              <b>{e[1]}</b>
              <small>{e[2]}</small>
            </div>
          </div>
        ))}
        <label className="panel-field">
          <span>Asignar responsable</span>
          <select>
            <option>Patricia Gutiérrez</option>
            <option>Supervisor CBB</option>
          </select>
        </label>
        <label className="panel-field">
          <span>Comentario</span>
          <textarea placeholder="Describe la gestión realizada..." />
        </label>
        <div className="detail-actions">
          <button
            className="btn secondary"
            onClick={() => notify("Excepción marcada como encontrada")}
          >
            Marcar encontrada
          </button>
          <button className="btn primary" onClick={() => notify("Gestión guardada")}>
            Guardar gestión
          </button>
        </div>
      </aside>
    </div>
  );
}

function LogPickups({ notify }: { notify: (s: string) => void }) {
  const [tab, setTab] = useState("En bolsa");
  return (
    <div className="assignment-grid">
      <section className="panel assignment-map">
        <div className="internal-panel-head">
          <div>
            <h2>Mapa de recojos</h2>
            <p>14 solicitudes · 8 mensajeros cercanos</p>
          </div>
          <button>
            <Icon name="auto_awesome" size={18} /> Asignación automática
          </button>
        </div>
        <div className="operations-map pickup-map">
          <div className="map-roads" />
          {[1, 2, 3, 4, 5].map((n, i) => (
            <span className={`pickup-map-pin p${i}`} key={n}>
              {n}
            </span>
          ))}
          <button className="courier-marker green" style={{ left: "54%", top: "48%" }}>
            <Icon name="two_wheeler" size={18} />
            <span>JM</span>
          </button>
        </div>
      </section>
      <aside className="panel pickup-queue">
        <div className="queue-tabs">
          {["En bolsa", "Asignados", "En curso"].map((t) => (
            <button className={tab === t ? "active" : ""} onClick={() => setTab(t)} key={t}>
              {t}
              <span>{t === "En bolsa" ? 4 : t === "Asignados" ? 7 : 3}</span>
            </button>
          ))}
        </div>
        {[
          ["Tienda Kantuta SRL", "1,2 km", "3 bultos", "10:00–12:00", "12 min"],
          ["Farmacia Vida", "2,4 km", "1 bulto", "Antes de 13:00", "8 min"],
          ["Textiles Oriente", "3,1 km", "5 bultos", "14:00–16:00", "3 min"],
        ].map((p, i) => (
          <article className="queue-card" key={p[0]}>
            <div>
              <span>{i + 1}</span>
              <div>
                <b>{p[0]}</b>
                <small>
                  <Icon name="location_on" size={14} /> Equipetrol · {p[1]}
                </small>
              </div>
              <time>{p[4]}</time>
            </div>
            <p>
              <span>{p[2]}</span>
              <span>{p[3]}</span>
            </p>
            <div>
              <select>
                <option>Juan Mamani · 1,1 km</option>
                <option>Luis Choque · 2,6 km</option>
              </select>
              <button onClick={() => notify(`Recojo de ${p[0]} asignado`)}>Asignar</button>
            </div>
          </article>
        ))}
      </aside>
    </div>
  );
}

function LogRoutes({ notify }: { notify: (s: string) => void }) {
  return (
    <>
      <div className="route-planner-steps">
        <div className="done">
          <span>
            <Icon name="check" size={18} />
          </span>
          <b>1. Piezas disponibles</b>
          <small>142 piezas listas</small>
        </div>
        <i />
        <div className="done">
          <span>
            <Icon name="check" size={18} />
          </span>
          <b>2. Asignar zonas</b>
          <small>6 zonas asignadas</small>
        </div>
        <i />
        <div className="active">
          <span>3</span>
          <b>Optimizar y publicar</b>
          <small>Revisa las rutas</small>
        </div>
      </div>
      <div className="route-planner-grid">
        <section className="panel">
          <div className="internal-panel-head">
            <div>
              <h2>Vista de rutas</h2>
              <p>6 rutas · 142 piezas · 96 paradas</p>
            </div>
            <button onClick={() => notify("Rutas recalculadas")}>
              <Icon name="refresh" size={18} /> Recalcular
            </button>
          </div>
          <div className="operations-map planner-map">
            <div className="map-roads" />
            {["#0f4c81", "#f28c28", "#7357d8", "#1e8e3e"].map((c, i) => (
              <i className={`route-path rp${i}`} style={{ borderColor: c }} key={c} />
            ))}
            {[1, 2, 3, 4, 5, 6, 7].map((n, i) => (
              <span className={`route-stop rs${i}`} key={n}>
                {n}
              </span>
            ))}
          </div>
        </section>
        <aside className="panel planned-routes">
          <div className="internal-panel-head">
            <div>
              <h2>Rutas optimizadas</h2>
              <p>Ordenadas por hora de salida</p>
            </div>
          </div>
          {[
            ["Z07", "Juan Mamani", "18 paradas", "32 km", "14:20", "86%"],
            ["Z03", "Luis Choque", "16 paradas", "28 km", "13:50", "72%"],
            ["Z05", "María Vaca", "14 paradas", "24 km", "13:35", "64%"],
          ].map((r, i) => (
            <article key={r[0]}>
              <span className={`route-color rc${i}`} />
              <div>
                <b>
                  {r[0]} · {r[1]}
                </b>
                <p>
                  {r[2]} · {r[3]} · termina {r[4]}
                </p>
                <i>
                  <em style={{ width: r[5] }} />
                </i>
              </div>
              <strong>{r[5]}</strong>
              <button>
                <Icon name="drag_indicator" />
              </button>
            </article>
          ))}
          <button
            className="btn accent large full"
            onClick={() => notify("Rutas publicadas en los celulares")}
          >
            <Icon name="send" /> Publicar rutas
          </button>
        </aside>
      </div>
    </>
  );
}

function WarehouseReadings({ notify }: { notify: (s: string) => void }) {
  const [mode, setMode] = useState("Llegada");
  const [read, setRead] = useState(false);
  return (
    <div className="warehouse-layout">
      <section className="panel scan-operation">
        <div className="scan-modes">
          {["Llegada", "Ubicar", "Salida", "Inventario"].map((m) => (
            <button className={mode === m ? "active" : ""} onClick={() => setMode(m)} key={m}>
              <Icon
                name={
                  m === "Llegada"
                    ? "move_to_inbox"
                    : m === "Ubicar"
                      ? "shelves"
                      : m === "Salida"
                        ? "output"
                        : "inventory"
                }
              />
              {m}
            </button>
          ))}
        </div>
        <div className={`warehouse-scan-result ${read ? "success" : ""}`}>
          <small>ÚLTIMO CÓDIGO LEÍDO</small>
          <strong className="mono">{read ? "BCP-00012345-1/2" : "—"}</strong>
          {read ? (
            <span>
              <Icon name="check_circle" /> LECTURA CORRECTA
            </span>
          ) : (
            <p>Escanea una pieza con el lector o ingresa el código</p>
          )}
        </div>
        <div className="warehouse-input">
          <Icon name="barcode_scanner" />
          <input
            placeholder="Código de pieza"
            onKeyDown={(e) => {
              if (e.key === "Enter") {
                setRead(true);
                notify("Pieza leída correctamente");
              }
            }}
          />
          <button onClick={() => setRead(true)}>Registrar</button>
        </div>
        {read && (
          <div className="read-piece-detail">
            <span>
              <Icon name="inventory_2" />
            </span>
            <div>
              <b>Destino: Santa Cruz · Z07</b>
              <small>Guía BCP-00012345 · Ana Flores</small>
            </div>
            <Status tone="green">OK</Status>
          </div>
        )}
      </section>
      <aside className="panel reading-session">
        <div className="internal-panel-head">
          <div>
            <h2>Sesión de lectura</h2>
            <p>Hoy · Patricia Gutiérrez</p>
          </div>
          <Status tone="green">Activa</Status>
        </div>
        <div className="reading-count">
          <strong>{read ? "25" : "24"}</strong>
          <span>
            lecturas<small>0 errores</small>
          </span>
        </div>
        {[
          ["10:42", "BCP-00012344-1/1", "SCZ · Z03"],
          ["10:41", "BCP-00012340-2/2", "SCZ · Z07"],
          ["10:40", "BCP-00012340-1/2", "SCZ · Z07"],
          ["10:38", "BCP-00012338-1/1", "SRE"],
        ].map((r) => (
          <div className="reading-row" key={r[1]}>
            <time>{r[0]}</time>
            <div>
              <b className="mono">{r[1]}</b>
              <small>{r[2]}</small>
            </div>
            <Icon name="check_circle" />
          </div>
        ))}
      </aside>
    </div>
  );
}

function InternalGuide() {
  const [tab, setTab] = useState("Resumen");
  const tabs = ["Resumen", "Piezas", "Tracking interno", "Ruta", "Cobros", "Auditoría"];
  return (
    <div className="guide-search-layout">
      <section className="panel guide-search-card">
        <h2>Buscar en toda la operación</h2>
        <p>Consulta por guía, pieza, celular, CI, nombre o manifiesto.</p>
        <div>
          <Icon name="search" />
          <input defaultValue="BCP-00012345" />
          <button>Buscar</button>
        </div>
        <small>Búsquedas recientes: BCP-00012377 · MAN-SCZ-00482 · 76543298</small>
      </section>
      <section className="panel internal-guide-detail">
        <div className="guide-detail-head">
          <div>
            <span className="eyebrow">GUÍA</span>
            <h2 className="mono">BCP-00012345</h2>
            <p>Valioso asegurado · 2 piezas · LPZ → CBB → SCZ</p>
          </div>
          <Status tone="orange">En camino</Status>
        </div>
        <div className="guide-tabs">
          {tabs.map((item) => (
            <button
              className={tab === item ? "active" : ""}
              onClick={() => setTab(item)}
              key={item}
            >
              {item}
            </button>
          ))}
        </div>
        <GuideTabContent tab={tab} />
      </section>
    </div>
  );
}

function GuideTabContent({ tab }: { tab: string }) {
  if (tab === "Resumen")
    return (
      <div className="guide-tab-content">
        <div className="guide-info-grid">
          <article>
            <span>Remitente</span>
            <b>Tienda Kantuta SRL</b>
            <small>Carla Rojas · +591 71234521</small>
          </article>
          <article>
            <span>Destinataria</span>
            <b>Ana Flores</b>
            <small>Equipetrol · Santa Cruz</small>
          </article>
          <article>
            <span>Servicio</span>
            <b>Express · Asegurado</b>
            <small>Compromiso 24 horas</small>
          </article>
          <article>
            <span>Ubicación actual</span>
            <b>Ruta Z07 · Juan Mamani</b>
            <small>GPS hace 1 min</small>
          </article>
          <article>
            <span>Origen</span>
            <b>La Paz Central</b>
            <small>Recojo 20/11 · 12:26</small>
          </article>
          <article>
            <span>Destino</span>
            <b>Santa Cruz Equipetrol</b>
            <small>ETA hoy · 10:00–12:00</small>
          </article>
          <article>
            <span>Peso tarifable</span>
            <b>3,5 kg</b>
            <small>2 piezas</small>
          </article>
          <article>
            <span>Importe total</span>
            <b>Bs 150,00</b>
            <small>Pagado con QR</small>
          </article>
        </div>
        <div className="guide-flags">
          <span>
            <Icon name="verified_user" size={18} /> Asegurado · Bs 5.000
          </span>
          <span>
            <Icon name="payments" size={18} /> COD · Bs 1.200
          </span>
          <span>
            <Icon name="fragile" size={18} /> Frágil
          </span>
          <span>
            <Icon name="person" size={18} /> Exige CI
          </span>
        </div>
      </div>
    );
  if (tab === "Piezas")
    return (
      <div className="guide-tab-content">
        <div className="guide-tab-heading">
          <div>
            <h3>2 piezas asociadas</h3>
            <p>Cada pieza puede tener ubicación y estado independiente.</p>
          </div>
          <button>
            <Icon name="print" size={18} /> Reimprimir etiquetas
          </button>
        </div>
        <div className="guide-piece-grid">
          {[
            [
              "BCP-00012345-1/2",
              "Caja · 2,0 kg",
              "En camino",
              "Vehículo 2345-KLM",
              "SACA-CBB-SCZ-041",
              "30 × 25 × 20 cm",
            ],
            [
              "BCP-00012345-2/2",
              "Caja · 1,5 kg",
              "En camino",
              "Vehículo 2345-KLM",
              "SACA-CBB-SCZ-041",
              "25 × 20 × 15 cm",
            ],
          ].map((p) => (
            <article key={p[0]}>
              <div>
                <span>
                  <Icon name="package_2" />
                </span>
                <div>
                  <b className="mono">{p[0]}</b>
                  <small>
                    {p[1]} · {p[5]}
                  </small>
                </div>
                <Status tone="orange">{p[2]}</Status>
              </div>
              <p>
                <span>Ubicación actual</span>
                <b>{p[3]}</b>
              </p>
              <p>
                <span>Último contenedor</span>
                <b className="mono">{p[4]}</b>
              </p>
              <button>
                Ver tracking de la pieza <Icon name="arrow_forward" size={17} />
              </button>
            </article>
          ))}
        </div>
      </div>
    );
  if (tab === "Tracking interno")
    return (
      <div className="guide-tab-content">
        <div className="guide-tab-heading">
          <div>
            <h3>Historial operativo completo</h3>
            <p>Incluye dispositivo, usuario, GPS y eventos internos.</p>
          </div>
          <button>
            <Icon name="add" size={18} /> Evento manual
          </button>
        </div>
        <div className="full-tracking">
          {[
            [
              "two_wheeler",
              "Salió a reparto · RUT",
              "Hoy 08:32",
              "Juan Mamani",
              "Android JM-04",
              "−17.7834, −63.1821",
            ],
            [
              "qr_code_scanner",
              "Carga de vehículo",
              "Hoy 08:14",
              "Juan Mamani",
              "Android JM-04",
              "Almacén SCZ",
            ],
            [
              "inventory",
              "Ubicada en zona de salida",
              "Hoy 06:38",
              "Patricia Gutiérrez",
              "WH-SCZ-02",
              "SAL-Z07-03",
            ],
            [
              "move_to_inbox",
              "Recepción física en SCZ",
              "Hoy 06:14",
              "Patricia Gutiérrez",
              "WH-SCZ-02",
              "Andén A2",
            ],
            [
              "departure_board",
              "Arribo despacho DES-CBB-SCZ-00842",
              "Hoy 05:48",
              "Sistema",
              "Integración transporte",
              "Hub SCZ",
            ],
            [
              "inventory_2",
              "Consolidada en SACA-CBB-SCZ-041",
              "20/11 22:05",
              "Mario Lima",
              "WH-CBB-01",
              "Hub CBB",
            ],
            [
              "local_shipping",
              "Recojo completado",
              "20/11 12:26",
              "Luis Choque",
              "Android LC-02",
              "La Paz",
            ],
          ].map((e, i) => (
            <div key={e[1]}>
              <span className={i === 0 ? "current" : ""}>
                <Icon name={e[0]} size={19} />
              </span>
              <div>
                <b>{e[1]}</b>
                <small>
                  {e[2]} · {e[3]}
                </small>
                <em>
                  {e[4]} · {e[5]}
                </em>
              </div>
              <button>
                <Icon name="more_vert" />
              </button>
            </div>
          ))}
        </div>
      </div>
    );
  if (tab === "Ruta")
    return (
      <div className="guide-tab-content">
        <div className="guide-tab-heading">
          <div>
            <h3>Ruta planificada</h3>
            <p>LPZ → Hub CBB → SCZ → Zona Z07</p>
          </div>
          <Status tone="green">En tiempo</Status>
        </div>
        <div className="route-legs">
          {[
            [
              "LPZ",
              "La Paz Central",
              "Recojo y clasificación",
              "Completado",
              "20/11 · 12:26",
              "20/11 · 18:10",
            ],
            [
              "CBB",
              "Hub Cochabamba",
              "Tránsito y consolidación",
              "Completado",
              "20/11 · 21:42",
              "20/11 · 22:30",
            ],
            [
              "SCZ",
              "Santa Cruz Equipetrol",
              "Recepción y salida a reparto",
              "En curso",
              "Hoy · 05:48",
              "Hoy · 08:32",
            ],
            ["Z07", "Equipetrol", "Entrega final", "Pendiente", "ETA 10:24", "Ventana 10:00–12:00"],
          ].map((r, i) => (
            <article className={i < 2 ? "done" : i === 2 ? "active" : ""} key={r[0]}>
              <span>{i < 2 ? <Icon name="check" size={18} /> : r[0]}</span>
              <div>
                <h3>{r[1]}</h3>
                <p>{r[2]}</p>
                <small>
                  {r[4]} → {r[5]}
                </small>
              </div>
              <Status tone={i < 2 ? "green" : i === 2 ? "blue" : "amber"}>{r[3]}</Status>
              {i < 3 && <i />}
            </article>
          ))}
        </div>
        <div className="route-manifest-link">
          <Icon name="description" />
          <div>
            <b>Manifiestos relacionados</b>
            <p>MAN-LPZ-CBB-00618 · MAN-CBB-SCZ-00842</p>
          </div>
          <button>Ver documentos</button>
        </div>
      </div>
    );
  if (tab === "Cobros")
    return (
      <div className="guide-tab-content guide-money-grid">
        <section>
          <h3>Importes del envío</h3>
          {[
            ["Flete Express", "Bs 65,00"],
            ["Prima de seguro", "Bs 75,00"],
            ["Recargo combustible", "Bs 10,00"],
          ].map((r) => (
            <p key={r[0]}>
              <span>{r[0]}</span>
              <b>{r[1]}</b>
            </p>
          ))}
          <div>
            <strong>Total pagado</strong>
            <strong>Bs 150,00</strong>
          </div>
        </section>
        <section>
          <h3>Pago del envío</h3>
          <div className="payment-record">
            <span>
              <Icon name="qr_code_2" />
            </span>
            <div>
              <b>Pago QR confirmado</b>
              <small>20/11/2026 · 09:18</small>
              <em>Referencia QR-89218451</em>
            </div>
            <Status tone="green">Conciliado</Status>
          </div>
          <div className="invoice-record">
            <Icon name="receipt_long" />
            <div>
              <b>Factura ERPbo N.º 1842</b>
              <small>CUF A8F2...92B1 · Emitida</small>
            </div>
            <button>Ver PDF</button>
          </div>
        </section>
        <section className="cod-record">
          <div>
            <Icon name="payments" />
            <span>
              <b>Contra entrega (COD)</b>
              <small>Cobrar al destinatario</small>
            </span>
          </div>
          <strong>Bs 1.200,00</strong>
          <Status tone="amber">Pendiente de cobro</Status>
        </section>
      </div>
    );
  return (
    <div className="guide-tab-content">
      <div className="guide-tab-heading">
        <div>
          <h3>Registro de auditoría</h3>
          <p>Cambios, consultas y acciones sensibles sobre la guía.</p>
        </div>
        <button>
          <Icon name="download" size={18} /> Exportar
        </button>
      </div>
      <table className="internal-table audit-table">
        <thead>
          <tr>
            <th>Fecha y hora</th>
            <th>Usuario</th>
            <th>Acción</th>
            <th>Origen</th>
            <th>Detalle</th>
          </tr>
        </thead>
        <tbody>
          {[
            [
              "Hoy · 09:52",
              "Patricia Gutiérrez",
              "Consultó la guía",
              "Web · 190.181.22.14",
              "Vista de resumen",
            ],
            [
              "Hoy · 08:34",
              "Sistema",
              "Envió WhatsApp",
              "API notificaciones",
              "Mensaje “En camino” leído",
            ],
            [
              "Hoy · 08:32",
              "Juan Mamani",
              "Registró evento RUT",
              "Android JM-04",
              "GPS validado · 18 m",
            ],
            ["20/11 · 18:12", "Mario Lima", "Cerró manifiesto", "Web CBB", "MAN-LPZ-CBB-00618"],
            [
              "20/11 · 12:28",
              "Luis Choque",
              "Adjuntó evidencia",
              "Android LC-02",
              "2 fotografías de recojo",
            ],
          ].map((r) => (
            <tr key={r[0] + r[2]}>
              {r.map((c, i) => (
                <td key={c}>{i === 1 ? <b>{c}</b> : c}</td>
              ))}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

function DispatchManifests({ notify }: { notify: (s: string) => void }) {
  const [selected, setSelected] = useState("DES-SCZ-LPZ-00481");
  const [printManifest, setPrintManifest] = useState<string | null>(null);
  const dispatches = [
    [
      "DES-SCZ-LPZ-00481",
      "SCZ → LPZ",
      "Flota Bolívar · Bus 124",
      "20:30",
      "84 piezas",
      "Preparando",
    ],
    [
      "DES-SCZ-CBB-00482",
      "SCZ → CBB",
      "Trans Copacabana · Bus 88",
      "18:00",
      "62 piezas",
      "Abierto",
    ],
    ["DES-SCZ-SRE-00479", "SCZ → SRE", "Trans Sucre · Bus 31", "08:00", "38 piezas", "En tránsito"],
  ];
  return (
    <div className="dispatch-workspace">
      <section className="panel dispatch-list">
        <div className="operational-tabs">
          <button className="active">
            Hoy <span>3</span>
          </button>
          <button>Próximos</button>
          <button>Historial</button>
        </div>
        <div className="internal-filters">
          <div>
            <Icon name="search" size={19} />
            <input placeholder="Buscar número de despacho" />
          </div>
        </div>
        {dispatches.map((d) => (
          <button
            className={selected === d[0] ? "active" : ""}
            onClick={() => setSelected(d[0])}
            key={d[0]}
          >
            <div>
              <b className="mono">{d[0]}</b>
              <Status
                tone={d[5] === "En tránsito" ? "green" : d[5] === "Preparando" ? "amber" : "blue"}
              >
                {d[5]}
              </Status>
            </div>
            <h3>{d[1]}</h3>
            <p>
              <Icon name="directions_bus" size={17} />
              {d[2]}
            </p>
            <small>
              Salida {d[3]}
              <b>{d[4]}</b>
            </small>
          </button>
        ))}
      </section>
      <section className="dispatch-detail">
        <div className="panel dispatch-summary">
          <div>
            <span className="eyebrow">DESPACHO SELECCIONADO</span>
            <h2 className="mono">{selected}</h2>
            <p>Tramo físico: Santa Cruz → La Paz</p>
          </div>
          <div>
            <Status tone="amber">Preparando</Status>
            <strong>Salida 20:30</strong>
          </div>
          <div className="dispatch-summary-stats">
            <p>
              <span>Transportista</span>
              <b>Flota Bolívar</b>
              <small>Bus 124 · Placa 4582-TRK</small>
            </p>
            <p>
              <span>Total</span>
              <b>84 piezas</b>
              <small>286,5 kg · 6 contenedores</small>
            </p>
            <p>
              <span>Hora de corte</span>
              <b>19:45</b>
              <small>Faltan 01 h 18 min</small>
            </p>
          </div>
        </div>
        <div className="manifest-heading">
          <div>
            <h2>Manifiestos por destino final</h2>
            <p>El despacho llega a LPZ, pero las piezas se separan según su siguiente destino.</p>
          </div>
          <button
            className="btn primary"
            onClick={() => notify("Nuevo manifiesto agregado al despacho")}
          >
            <Icon name="add" /> Agregar manifiesto
          </button>
        </div>
        <div className="destination-manifests">
          {[
            {
              code: "MAN-LPZ-00914",
              dest: "La Paz",
              route: "Destino final LPZ",
              pieces: "42 piezas",
              weight: "148,2 kg",
              next: "Entrega urbana y clasificación LPZ",
              transport: "Permanece en La Paz",
              icon: "location_city",
              tone: "blue",
            },
            {
              code: "MAN-ORU-00915",
              dest: "Oruro",
              route: "Vía Hub La Paz",
              pieces: "18 piezas",
              weight: "62,8 kg",
              next: "Salida LPZ → ORU · mañana 06:30",
              transport: "Flota Bolívar · Bus 218",
              icon: "directions_bus",
              tone: "orange",
            },
            {
              code: "MAN-EAL-00916",
              dest: "El Alto",
              route: "Vía Hub La Paz",
              pieces: "24 piezas",
              weight: "75,5 kg",
              next: "Salida LPZ → EAL · mañana 07:15",
              transport: "Furgón 3456-PQR · alternativa Taxi 82",
              icon: "airport_shuttle",
              tone: "purple",
            },
          ].map((m) => (
            <article key={m.code}>
              <div className="manifest-card-head">
                <span className={m.tone}>
                  <Icon name={m.icon} />
                </span>
                <div>
                  <small>DESTINO FINAL</small>
                  <h2>{m.dest}</h2>
                  <p>{m.route}</p>
                </div>
                <Status tone={m.tone}>{m.pieces}</Status>
              </div>
              <div className="manifest-code">
                <span>Manifiesto</span>
                <b className="mono">{m.code}</b>
                <button onClick={() => setPrintManifest(m.code)}>
                  <Icon name="print" size={18} />
                </button>
              </div>
              <div className="manifest-data">
                <p>
                  <span>Peso</span>
                  <b>{m.weight}</b>
                </p>
                <p>
                  <span>Siguiente despacho</span>
                  <b>{m.next}</b>
                </p>
                <p>
                  <span>Transporte previsto</span>
                  <b>{m.transport}</b>
                </p>
              </div>
              <div className="manifest-card-actions">
                <button>Ver piezas</button>
                <button>Editar</button>
                <button
                  onClick={() => {
                    setPrintManifest(m.code);
                    notify(`${m.code} listo para imprimir`);
                  }}
                >
                  Emitir manifiesto
                </button>
              </div>
            </article>
          ))}
        </div>
        <section className="panel dispatch-totals">
          <div>
            <Icon name="account_tree" />
            <span>
              <b>Conciliación del despacho</b>
              <small>42 LPZ + 18 ORU + 24 EAL</small>
            </span>
          </div>
          <strong>84 de 84 piezas asignadas</strong>
          <Status tone="green">Cuadrado</Status>
          <button
            className="btn accent"
            onClick={() => notify("Despacho emitido con 3 manifiestos")}
          >
            <Icon name="send" /> Emitir despacho
          </button>
        </section>
      </section>
      {printManifest && (
        <div className="manifest-print-backdrop">
          <div className="manifest-print-dialog">
            <div className="manifest-print-toolbar">
              <div>
                <span>
                  <Icon name="description" />
                </span>
                <div>
                  <h2>Imprimir manifiesto</h2>
                  <p>
                    {printManifest} · destino final{" "}
                    {printManifest.includes("ORU")
                      ? "Oruro"
                      : printManifest.includes("EAL")
                        ? "El Alto"
                        : "La Paz"}
                  </p>
                </div>
              </div>
              <div>
                <button className="btn tertiary" onClick={() => setPrintManifest(null)}>
                  Cerrar
                </button>
                <button
                  className="btn secondary"
                  onClick={() => notify("PDF del manifiesto descargado")}
                >
                  <Icon name="picture_as_pdf" /> PDF
                </button>
                <button
                  className="btn primary"
                  onClick={() => notify(`${printManifest} enviado a impresión`)}
                >
                  <Icon name="print" /> Imprimir
                </button>
              </div>
            </div>
            <ManifestPrintDocument code={printManifest} />
          </div>
        </div>
      )}
    </div>
  );
}

function ManifestPrintDocument({ code }: { code: string }) {
  const destination = code.includes("ORU") ? "Oruro" : code.includes("EAL") ? "El Alto" : "La Paz";
  const pieces = code.includes("ORU") ? 18 : code.includes("EAL") ? 24 : 42;
  return (
    <article className="manifest-print-document">
      <header>
        <div>
          <span>BCP</span>
          <p>
            <b>BC&PLUS COURIER BOLIVIA</b>
            <small>Manifiesto de transporte y transferencia</small>
          </p>
        </div>
        <div>
          <small>MANIFIESTO N.º</small>
          <strong className="mono">{code}</strong>
          <Status tone="blue">Emitido</Status>
        </div>
      </header>
      <section className="manifest-print-route">
        <div>
          <small>ORIGEN DEL DESPACHO</small>
          <strong>Santa Cruz · SCZ</strong>
          <p>Almacén Equipetrol</p>
        </div>
        <Icon name="arrow_forward" />
        <div>
          <small>HUB DE TRANSFERENCIA</small>
          <strong>La Paz · LPZ</strong>
          <p>Arribo previsto 05:30</p>
        </div>
        <Icon name="arrow_forward" />
        <div>
          <small>DESTINO FINAL</small>
          <strong>{destination}</strong>
          <p>
            {destination === "La Paz"
              ? "Distribución urbana"
              : destination === "Oruro"
                ? "Flota Bolívar · 06:30"
                : "Furgón / Taxi · 07:15"}
          </p>
        </div>
      </section>
      <section className="manifest-print-meta">
        <p>
          <span>Despacho físico</span>
          <b className="mono">DES-SCZ-LPZ-00481</b>
        </p>
        <p>
          <span>Transportista</span>
          <b>Flota Bolívar · Bus 124</b>
        </p>
        <p>
          <span>Fecha de salida</span>
          <b>21/11/2026 · 20:30</b>
        </p>
        <p>
          <span>Precintos</span>
          <b>PR-88214 / PR-88215</b>
        </p>
      </section>
      <table>
        <thead>
          <tr>
            <th>N.º</th>
            <th>Contenedor / pieza</th>
            <th>Guías</th>
            <th>Piezas</th>
            <th>Peso kg</th>
            <th>Observación</th>
          </tr>
        </thead>
        <tbody>
          {Array.from({ length: 5 }, (_, i) => (
            <tr key={i}>
              <td>{i + 1}</td>
              <td className="mono">{`SACA-${destination.slice(0, 3).toUpperCase()}-${String(i + 14).padStart(3, "0")}`}</td>
              <td>{i === 4 ? "3" : Math.floor(pieces / 5)}</td>
              <td>{i === 4 ? pieces - Math.floor(pieces / 5) * 4 : Math.floor(pieces / 5)}</td>
              <td>{(12.4 + i * 4.3).toFixed(1)}</td>
              <td>Sellado</td>
            </tr>
          ))}
        </tbody>
        <tfoot>
          <tr>
            <td colSpan={3}>TOTALES</td>
            <td>{pieces}</td>
            <td>
              {destination === "Oruro" ? "62,8" : destination === "El Alto" ? "75,5" : "148,2"}
            </td>
            <td>Cuadrado</td>
          </tr>
        </tfoot>
      </table>
      <section className="manifest-signatures">
        <div>
          <span>ENTREGA ORIGEN</span>
          <i />
          <b>Nombre, CI y firma</b>
        </div>
        <div>
          <span>TRANSPORTISTA</span>
          <i />
          <b>Nombre, CI y firma</b>
        </div>
        <div>
          <span>RECIBE EN HUB LPZ</span>
          <i />
          <b>Nombre, CI y firma</b>
        </div>
      </section>
      <footer>
        <Icon name="qr_code_2" size={58} />
        <p>
          <b>Documento verificable</b>
          <small>Generado el 21/11/2026 a las 18:42 · Usuario Patricia Gutiérrez</small>
        </p>
        <span>Página 1 de 1</span>
      </footer>
    </article>
  );
}

function ReceptionControl({ notify }: { notify: (s: string) => void }) {
  const [source, setSource] = useState<"trunk" | "messenger">("trunk");
  const [mode, setMode] = useState<"theoretical" | "physical">("theoretical");
  const [theoreticalDone, setTheoreticalDone] = useState(false);
  const [physicalCount, setPhysicalCount] = useState(82);
  const [messengerPhysicalCount, setMessengerPhysicalCount] = useState(16);
  const expected = source === "messenger" ? 18 : 84;
  const received = source === "messenger" ? messengerPhysicalCount : physicalCount;
  const setReceived = (next: number) =>
    source === "messenger" ? setMessengerPhysicalCount(next) : setPhysicalCount(next);
  return (
    <>
      <div className="reception-source-tabs">
        <button className={source === "trunk" ? "active" : ""} onClick={() => setSource("trunk")}>
          <Icon name="local_shipping" />
          <span>
            <b>Despacho troncal</b>
            <small>Recepción entre sucursales y hubs</small>
          </span>
        </button>
        <button
          className={source === "messenger" ? "active" : ""}
          onClick={() => {
            setSource("messenger");
            setTheoreticalDone(false);
          }}
        >
          <Icon name="two_wheeler" />
          <span>
            <b>Entrega de mensajero</b>
            <small>Minidespacho de recojos y pendientes</small>
          </span>
          <i>3</i>
        </button>
      </div>
      <div className="reception-layout">
        <section className="panel reception-main">
          <div className="reception-mode">
            <button
              className={mode === "theoretical" ? "active" : ""}
              onClick={() => setMode("theoretical")}
            >
              <span>
                <Icon name="fact_check" />
              </span>
              <div>
                <b>Recepción teórica</b>
                <small>
                  {source === "messenger"
                    ? "Confirma todo el minidespacho sin leer pieza por pieza"
                    : "Recibe todo usando el número de despacho"}
                </small>
              </div>
              <Icon
                name={mode === "theoretical" ? "radio_button_checked" : "radio_button_unchecked"}
              />
            </button>
            <button
              className={mode === "physical" ? "active" : ""}
              onClick={() => setMode("physical")}
            >
              <span>
                <Icon name="barcode_scanner" />
              </span>
              <div>
                <b>Recepción física</b>
                <small>Escanea cada pieza como en un inventario</small>
              </div>
              <Icon
                name={mode === "physical" ? "radio_button_checked" : "radio_button_unchecked"}
              />
            </button>
          </div>
          <div className="reception-dispatch-search">
            <label>
              {source === "messenger" ? "Minidespacho del mensajero" : "Número de despacho"}
            </label>
            <div>
              <Icon name="search" />
              <input
                defaultValue={source === "messenger" ? "MIN-JM-SCZ-00218" : "DES-CBB-SCZ-00842"}
              />
              <button>Cargar {source === "messenger" ? "entrega" : "despacho"}</button>
            </div>
          </div>
          <div className="incoming-dispatch">
            <div>
              <span>{source === "messenger" ? "JM" : "CBB"}</span>
              <i>
                <Icon name="arrow_forward" />
              </i>
              <span>SCZ</span>
            </div>
            <div>
              <b className="mono">
                {source === "messenger" ? "MIN-JM-SCZ-00218" : "DES-CBB-SCZ-00842"}
              </b>
              <p>
                {source === "messenger"
                  ? "Juan Mamani · Moto 2345-KLM · Playa de descarga 18:36"
                  : "Trans Copacabana · Bus 88 · Arribó hoy 05:48"}
              </p>
            </div>
            <Status tone="blue">{expected} piezas esperadas</Status>
          </div>
          {source === "messenger" && (
            <div className="messenger-handover-note">
              <Icon name="campaign" />
              <div>
                <b>Observación informada por el mensajero</b>
                <p>
                  La guía <span className="mono">BCP-00012418</span> contiene un sobre y una caja
                  con baterías. Solicita revisión de clasificación antes de consolidar.
                </p>
              </div>
              <Status tone="red">Revisar</Status>
            </div>
          )}
          {mode === "theoretical" ? (
            <div className="theoretical-reception">
              <div className={theoreticalDone ? "complete" : ""}>
                <span>
                  <Icon name={theoreticalDone ? "check_circle" : "inventory_2"} size={34} />
                </span>
                <div>
                  <h2>
                    {theoreticalDone
                      ? "Recepción teórica completada"
                      : source === "messenger"
                        ? "Recibir todo el minidespacho"
                        : "Recibir todo el despacho"}
                  </h2>
                  <p>
                    {theoreticalDone
                      ? `Las ${expected} piezas fueron marcadas como recibidas en SCZ.`
                      : source === "messenger"
                        ? "El funcionario confirma la entrega completa del mensajero. Las observadas quedan retenidas."
                        : "El sistema asumirá que todo lo que salió de CBB llegó a SCZ."}
                  </p>
                </div>
              </div>
              <div className="theoretical-warning">
                <Icon name="info" />
                <p>
                  <b>Esta recepción no verifica las piezas una por una.</b>
                  <span>
                    Puedes iniciar después una recepción física para identificar faltantes,
                    sobrantes o daños.
                  </span>
                </p>
              </div>
              <button
                className="btn primary large full"
                disabled={theoreticalDone}
                onClick={() => {
                  setTheoreticalDone(true);
                  notify(`${expected} piezas recibidas teóricamente`);
                }}
              >
                <Icon name="done_all" />
                {theoreticalDone
                  ? "Despacho recibido"
                  : `Confirmar recepción teórica de ${expected} piezas`}
              </button>
            </div>
          ) : (
            <div className="physical-reception">
              <div className="physical-progress">
                <div>
                  <span>Progreso de recepción física</span>
                  <strong>
                    {received} de {expected}
                  </strong>
                </div>
                <i>
                  <em style={{ width: `${(received / expected) * 100}%` }} />
                </i>
                <p>
                  <span>
                    <b>{received}</b> correctas
                  </span>
                  <span>
                    <b>0</b> sobrantes
                  </span>
                  <span className="missing">
                    <b>{expected - received}</b> pendientes
                  </span>
                </p>
              </div>
              <div className="physical-scanner">
                <small>ESCANEA LA SIGUIENTE PIEZA</small>
                <Icon name="barcode_scanner" size={38} />
                <input
                  placeholder="Código de pieza"
                  onKeyDown={(e) => {
                    if (e.key === "Enter" && received < expected) setReceived(received + 1);
                  }}
                />
                <button onClick={() => setReceived(Math.min(expected, received + 1))}>
                  Simular lectura
                </button>
              </div>
              <div className="physical-last-read">
                <span>
                  <Icon name="check_circle" />
                </span>
                <div>
                  <b className="mono">
                    {source === "messenger" ? "BCP-00012418-2/2" : "BCP-00012340-2/2"}
                  </b>
                  <small>
                    {source === "messenger"
                      ? "Observada · Caja terrestre con baterías · retenida"
                      : "Correcta · Destino SCZ · leída hace 12 s"}
                  </small>
                </div>
                <Status tone={source === "messenger" ? "red" : "green"}>
                  {source === "messenger" ? "Reproceso" : "OK"}
                </Status>
              </div>
              <button
                className="btn primary large full"
                disabled={received < expected}
                onClick={() =>
                  notify(
                    source === "messenger"
                      ? "Recepción física cerrada con 1 guía enviada a reproceso"
                      : "Recepción física cerrada sin diferencias",
                  )
                }
              >
                <Icon name="check" /> Cerrar recepción física
              </button>
            </div>
          )}
        </section>
        <aside className="panel reception-control">
          <div className="internal-panel-head">
            <div>
              <h2>Control del despacho</h2>
              <p>
                {source === "messenger"
                  ? "Conciliación de la entrega en playa"
                  : "Resumen por destino final"}
              </p>
            </div>
          </div>
          {(source === "messenger"
            ? [
                ["Recojos conformes", "15", "15", "0"],
                ["Pendientes devueltos", "2", "2", "0"],
                ["Guías observadas", "1", "1", "1"],
              ]
            : [
                ["Santa Cruz", "62", "62", "0"],
                ["Sucre vía SCZ", "14", "13", "1"],
                ["Trinidad vía SCZ", "8", "7", "1"],
              ]
          ).map((r) => (
            <div className="reception-destination" key={r[0]}>
              <div>
                <b>{r[0]}</b>
                <small>
                  Esperado {r[1]} · leído {mode === "physical" ? r[2] : "—"}
                </small>
              </div>
              {source === "messenger" && r[3] !== "0" ? (
                <Status tone="red">A reproceso</Status>
              ) : mode === "physical" ? (
                <Status tone={r[3] === "0" ? "green" : source === "messenger" ? "red" : "amber"}>
                  {r[3] === "0"
                    ? "Completo"
                    : source === "messenger"
                      ? "A reproceso"
                      : `${r[3]} pendiente`}
                </Status>
              ) : (
                <Status tone="blue">En despacho</Status>
              )}
            </div>
          ))}
          <div className="reception-documents">
            <h3>Documentos</h3>
            <button>
              <Icon name="description" />
              <span>
                <b>{source === "messenger" ? "Minidespacho móvil" : "Manifiesto origen"}</b>
                <small>
                  {source === "messenger" ? "MIN-JM-SCZ-00218.pdf" : "MAN-CBB-00842.pdf"}
                </small>
              </span>
              <Icon name="download" />
            </button>
            <button>
              <Icon name="photo_library" />
              <span>
                <b>Evidencias de transporte</b>
                <small>4 fotografías</small>
              </span>
              <Icon name="chevron_right" />
            </button>
          </div>
        </aside>
      </div>
    </>
  );
}

function ShipmentReprocessing({ notify }: { notify: (s: string) => void }) {
  const [selected, setSelected] = useState(0);
  const [step, setStep] = useState<"review" | "split" | "done">("review");
  const observed = [
    {
      guide: "BCP-00012418",
      client: "Electro Hogar SRL",
      origin: "Recojo · Juan Mamani",
      issue: "Sobre + caja terrestre",
      age: "Hace 18 min",
    },
    {
      guide: "BCP-00012411",
      client: "Farmacia Vida",
      origin: "Recepción física",
      issue: "Contenido con batería no declarado",
      age: "Hace 31 min",
    },
    {
      guide: "BCP-00012396",
      client: "Importadora Norte",
      origin: "Control de almacén",
      issue: "Caja aérea dudosa",
      age: "Hace 1 h",
    },
  ];
  const current = observed[selected];

  return (
    <div className="reprocess-workspace">
      <section className="panel reprocess-queue">
        <div className="internal-panel-head">
          <div>
            <h2>Envíos retenidos</h2>
            <p>3 guías requieren clasificación</p>
          </div>
          <Status tone="red">3 pendientes</Status>
        </div>
        <div className="internal-filters">
          <div>
            <Icon name="search" size={18} />
            <input placeholder="Buscar guía o cliente" />
          </div>
        </div>
        {observed.map((item, index) => (
          <button
            className={selected === index ? "active" : ""}
            key={item.guide}
            onClick={() => {
              setSelected(index);
              setStep("review");
            }}
          >
            <span>
              <Icon name={index === 0 ? "battery_alert" : "warning"} />
            </span>
            <div>
              <b className="mono">{item.guide}</b>
              <strong>{item.client}</strong>
              <small>{item.issue}</small>
            </div>
            <time>{item.age}</time>
          </button>
        ))}
      </section>

      <section className="panel reprocess-detail">
        <div className="reprocess-head">
          <div>
            <span className="eyebrow">GUÍA COMPUESTA OBSERVADA</span>
            <h2 className="mono">{current.guide}</h2>
            <p>
              {current.client} · {current.origin}
            </p>
          </div>
          <Status tone={step === "done" ? "green" : "red"}>
            {step === "done" ? "Reprocesada" : "Retenida"}
          </Status>
        </div>

        <div className="reprocess-steps">
          {[
            ["1", "Verificar piezas"],
            ["2", "Separar y reclasificar"],
            ["3", "Generar y avisar"],
          ].map((item, index) => (
            <div
              className={
                (step === "review" ? 0 : step === "split" ? 1 : 2) === index
                  ? "active"
                  : (step === "split" && index === 0) || step === "done"
                    ? "done"
                    : ""
              }
              key={item[0]}
            >
              <span>{step === "done" || (step === "split" && index === 0) ? "✓" : item[0]}</span>
              <b>{item[1]}</b>
            </div>
          ))}
        </div>

        {step === "review" && (
          <>
            <div className="shipment-composition">
              <div className="composition-title">
                <span>
                  <Icon name="account_tree" />
                </span>
                <div>
                  <h3>Composición declarada por el cliente</h3>
                  <p>2 piezas creadas dentro de una sola guía</p>
                </div>
              </div>
              <article className="compatible">
                <span>
                  <Icon name="mail" />
                </span>
                <div>
                  <small>PIEZA 1/2</small>
                  <b>Sobre · Documentos</b>
                  <p>0,3 kg · Apto para transporte aéreo</p>
                </div>
                <Status tone="blue">Sobre</Status>
              </article>
              <article className="incompatible">
                <span>
                  <Icon name="battery_alert" />
                </span>
                <div>
                  <small>PIEZA 2/2</small>
                  <b>Caja · Equipo con batería de litio</b>
                  <p>3,8 kg · Solo transporte terrestre</p>
                </div>
                <Status tone="red">Terrestre</Status>
              </article>
              <div className="compatibility-alert">
                <Icon name="block" />
                <p>
                  <b>Esta combinación no puede continuar en una misma guía.</b>
                  <span>
                    Sobres y cajas aéreas pueden viajar juntos. Una caja terrestre debe separarse
                    porque cambia el servicio, la ruta y el SLA.
                  </span>
                </p>
              </div>
            </div>
            <div className="shipment-type-rules">
              <h3>Reglas de compatibilidad</h3>
              {[
                ["mail", "Sobres", "Aéreo", "Con sobres y cajas aéreas", "green"],
                ["package_2", "Cajas aéreas", "Aéreo", "Con sobres y cajas aéreas", "green"],
                [
                  "local_shipping",
                  "Cajas terrestres",
                  "Terrestre",
                  "Solo con piezas terrestres",
                  "red",
                ],
                [
                  "inventory_2",
                  "Carga especial",
                  "Evaluación",
                  "Requiere validación manual",
                  "amber",
                ],
              ].map((rule) => (
                <article key={rule[1]}>
                  <span>
                    <Icon name={rule[0]} />
                  </span>
                  <div>
                    <b>{rule[1]}</b>
                    <small>{rule[2]}</small>
                  </div>
                  <p>{rule[3]}</p>
                  <Status tone={rule[4]}>{rule[4] === "green" ? "Compatible" : "Separar"}</Status>
                </article>
              ))}
            </div>
            <div className="reprocess-actions">
              <button className="btn secondary" onClick={() => notify("Observación guardada")}>
                Solicitar información
              </button>
              <button className="btn primary" onClick={() => setStep("split")}>
                <Icon name="call_split" /> Desarmar guía
              </button>
            </div>
          </>
        )}

        {step === "split" && (
          <>
            <div className="split-result">
              <div className="split-source">
                <small>GUÍA ORIGINAL</small>
                <b className="mono">BCP-00012418</b>
                <span>2 piezas · Express aéreo</span>
              </div>
              <Icon name="call_split" size={32} />
              <div className="split-destinations">
                <article>
                  <Status tone="blue">Conserva guía</Status>
                  <b className="mono">BCP-00012418</b>
                  <strong>1 sobre · Express aéreo</strong>
                  <span>Entrega estimada: mañana</span>
                </article>
                <article>
                  <Status tone="orange">Nueva guía</Status>
                  <b className="mono">BCP-00012431</b>
                  <strong>1 caja · Servicio terrestre</strong>
                  <span>Entrega estimada: 3–5 días</span>
                </article>
              </div>
            </div>
            <div className="reclassification-form">
              <div>
                <label>
                  Motivo del reproceso
                  <select>
                    <option>Contenido restringido para transporte aéreo</option>
                  </select>
                </label>
                <label>
                  Clasificación detectada
                  <select>
                    <option>Batería de litio · Terrestre obligatorio</option>
                  </select>
                </label>
              </div>
              <label>
                Observación al cliente
                <textarea
                  rows={3}
                  defaultValue="Separamos la pieza con batería por normativa de transporte. El sobre mantiene su entrega aérea y la caja continuará por vía terrestre con una nueva guía."
                />
              </label>
              <div className="client-notification-preview">
                <Icon name="chat" />
                <div>
                  <b>Notificación automática por WhatsApp y correo</b>
                  <p>
                    Incluye ambas guías, motivo, nuevas fechas estimadas y cualquier diferencia de
                    tarifa.
                  </p>
                </div>
                <span>Activa</span>
              </div>
            </div>
            <div className="reprocess-actions">
              <button className="btn secondary" onClick={() => setStep("review")}>
                Atrás
              </button>
              <button
                className="btn primary"
                onClick={() => {
                  setStep("done");
                  notify("Nueva guía BCP-00012431 generada y cliente notificado");
                }}
              >
                <Icon name="add_task" /> Confirmar división y generar guía
              </button>
            </div>
          </>
        )}

        {step === "done" && (
          <div className="reprocess-success">
            <span>
              <Icon name="check_circle" size={44} />
            </span>
            <h2>Envío reclasificado correctamente</h2>
            <p>
              La caja terrestre fue retirada de la guía original y ahora continúa como{" "}
              <b className="mono">BCP-00012431</b>.
            </p>
            <div>
              <span>
                <Icon name="print" /> 1 sticker nuevo pendiente de impresión
              </span>
              <span>
                <Icon name="chat" /> Cliente notificado por WhatsApp
              </span>
              <span>
                <Icon name="route" /> Pieza enviada a consolidación terrestre
              </span>
            </div>
            <button className="btn primary" onClick={() => setStep("review")}>
              Procesar siguiente observación
            </button>
          </div>
        )}
      </section>
    </div>
  );
}

function DeliveryConsolidation({ notify }: { notify: (s: string) => void }) {
  const [selected, setSelected] = useState("Z07");
  const [count, setCount] = useState(17);
  const [published, setPublished] = useState(false);
  const routes = [
    ["Z07", "Equipetrol", "Juan Mamani", "18", "28,5 kg", "06:30"],
    ["Z03", "Centro", "Luis Choque", "16", "24,2 kg", "06:45"],
    ["Z05", "Norte", "María Vaca", "14", "19,8 kg", "07:00"],
  ];
  const current = routes.find((route) => route[0] === selected) || routes[0];

  return (
    <>
      <div className="consolidation-day-banner">
        <span>
          <Icon name="event_available" />
        </span>
        <div>
          <small>PREPARACIÓN ANTICIPADA</small>
          <h2>Consolidación para entregas de mañana</h2>
          <p>Viernes 22 de noviembre · corte operativo hoy a las 21:00</p>
        </div>
        <Status tone={published ? "green" : "orange"}>
          {published ? "Publicada" : "En preparación"}
        </Status>
      </div>
      <div className="delivery-consolidation">
        <section className="panel delivery-route-list">
          <div className="internal-panel-head">
            <div>
              <h2>Minidespachos por zona</h2>
              <p>Separación por vehículo y mensajero</p>
            </div>
          </div>
          {routes.map((route) => (
            <button
              className={selected === route[0] ? "active" : ""}
              key={route[0]}
              onClick={() => {
                setSelected(route[0]);
                setCount(route[0] === "Z07" ? 17 : Number(route[3]));
              }}
            >
              <span>{route[0]}</span>
              <div>
                <b>{route[1]}</b>
                <small>
                  {route[2]} · {route[3]} piezas
                </small>
              </div>
              <Status tone={route[0] === "Z07" && count < 18 ? "orange" : "green"}>
                {route[0] === "Z07" && count < 18 ? "Separando" : "Listo"}
              </Status>
            </button>
          ))}
        </section>
        <section className="panel mini-dispatch-builder">
          <div className="mini-dispatch-head">
            <div>
              <span className="eyebrow">MINIDESPACHO DE ENTREGA</span>
              <h2 className="mono">MIN-SCZ-{current[0]}-0042</h2>
              <p>
                Zona {current[1]} · {current[2]} · salida {current[5]}
              </p>
            </div>
            <button className="btn secondary">
              <Icon name="print" /> Etiquetas de bolsa
            </button>
          </div>
          <div className="mini-dispatch-stats">
            <p>
              <span>Piezas</span>
              <b>
                {count} / {current[3]}
              </b>
            </p>
            <p>
              <span>Peso</span>
              <b>{current[4]}</b>
            </p>
            <p>
              <span>Vehículo</span>
              <b>2345-KLM</b>
            </p>
            <p>
              <span>Retiro previsto</span>
              <b>Mañana {current[5]}</b>
            </p>
          </div>
          <div className="separation-scanner">
            <div>
              <small>SEPARACIÓN UNA A UNA</small>
              <h3>Escanea la correspondencia para asignarla al minidespacho</h3>
            </div>
            <div>
              <Icon name="barcode_scanner" size={31} />
              <input placeholder="Código de sobre o caja" />
              <button
                disabled={count >= Number(current[3])}
                onClick={() => {
                  setCount(Math.min(Number(current[3]), count + 1));
                  if (count + 1 === Number(current[3]))
                    notify(`Minidespacho de ${current[0]} completado`);
                }}
              >
                Simular lectura
              </button>
            </div>
          </div>
          <div className="consolidated-pieces">
            {[
              ["BCP-00012502-1/1", "Sobre", "Parada 3 · Av. San Martín"],
              ["BCP-00012496-1/2", "Caja aérea", "Parada 5 · Calle 8 Oeste"],
              ["BCP-00012492-1/1", "Sobre", "Parada 7 · Los Pinos"],
            ].map((piece, index) => (
              <div key={piece[0]}>
                <Icon name={index === 1 ? "package_2" : "mail"} />
                <span>
                  <b className="mono">{piece[0]}</b>
                  <small>
                    {piece[1]} · {piece[2]}
                  </small>
                </span>
                <Icon name="check_circle" />
              </div>
            ))}
          </div>
          <div className="mini-dispatch-actions">
            <span>
              <Icon name="info" />
              El mensajero podrá recibir este despacho de forma teórica, física o aleatoria.
            </span>
            <button
              className="btn primary"
              disabled={count < Number(current[3]) || published}
              onClick={() => {
                setPublished(true);
                notify("Minidespachos publicados en StageMessenger");
              }}
            >
              <Icon name="send" /> {published ? "Publicado" : "Cerrar y publicar para mañana"}
            </button>
          </div>
        </section>
      </div>
    </>
  );
}

function WarehouseInventory({ notify }: { notify: (s: string) => void }) {
  const [active, setActive] = useState(false);
  const [count, setCount] = useState(184);
  return (
    <>
      <div className="inventory-kpis internal-kpi-grid four">
        <InternalKpi
          icon="inventory"
          label="Piezas teóricas"
          value="186"
          change="Almacén SCZ"
          tone="blue"
        />
        <InternalKpi
          icon="barcode_scanner"
          label="Contadas"
          value={active ? String(count) : "—"}
          change={active ? "98,9% avance" : "Inventario no iniciado"}
          tone="green"
        />
        <InternalKpi
          icon="remove_circle"
          label="Faltantes"
          value={active ? "2" : "—"}
          change={active ? "Requieren conciliación" : "Sin conteo"}
          tone="red"
        />
        <InternalKpi
          icon="add_circle"
          label="Sobrantes"
          value="0"
          change="Sin diferencias"
          tone="orange"
        />
      </div>
      <div className="inventory-layout">
        <section className="panel inventory-session">
          <div className="internal-panel-head">
            <div>
              <h2>{active ? "Inventario en curso" : "Nuevo inventario"}</h2>
              <p>Cuenta las piezas por almacén, zona o ubicación.</p>
            </div>
            {active && <Status tone="green">Activo</Status>}
          </div>
          {!active ? (
            <div className="inventory-setup">
              <div className="form-grid">
                <label className="field">
                  <span>Almacén</span>
                  <select>
                    <option>SCZ · Almacén principal</option>
                    <option>SCZ · Custodia</option>
                  </select>
                </label>
                <label className="field">
                  <span>Alcance</span>
                  <select>
                    <option>Todo el almacén</option>
                    <option>Zona específica</option>
                    <option>Ubicación específica</option>
                  </select>
                </label>
                <label className="field">
                  <span>Tipo de conteo</span>
                  <select>
                    <option>Inventario completo</option>
                    <option>Conteo cíclico</option>
                  </select>
                </label>
                <Field label="Responsable" value="Patricia Gutiérrez" />
              </div>
              <div className="inventory-scope">
                <Icon name="warehouse" />
                <div>
                  <b>186 piezas teóricas</b>
                  <p>12 zonas · 48 ubicaciones · corte al 21/11/2026 10:45</p>
                </div>
              </div>
              <button
                className="btn primary large"
                onClick={() => {
                  setActive(true);
                  notify("Inventario INV-SCZ-00218 iniciado");
                }}
              >
                <Icon name="play_arrow" /> Iniciar inventario
              </button>
            </div>
          ) : (
            <div className="inventory-counting">
              <div className="inventory-id">
                <span>INVENTARIO</span>
                <b className="mono">INV-SCZ-00218</b>
                <small>Iniciado hoy 10:45 · Patricia Gutiérrez</small>
              </div>
              <div className="inventory-location">
                <span>
                  <Icon name="shelves" />
                </span>
                <div>
                  <small>UBICACIÓN ACTIVA</small>
                  <strong>A-03-2</strong>
                  <p>Zona A · Estante 03 · Nivel 2</p>
                </div>
                <button>Cambiar</button>
              </div>
              <div className="inventory-scan">
                <Icon name="barcode_scanner" size={30} />
                <input
                  placeholder="Escanea una pieza"
                  onKeyDown={(e) => {
                    if (e.key === "Enter") setCount(Math.min(186, count + 1));
                  }}
                />
                <button onClick={() => setCount(Math.min(186, count + 1))}>Leer</button>
              </div>
              <div className="inventory-progress">
                <div>
                  <span>Avance total</span>
                  <strong>{count} de 186</strong>
                </div>
                <i>
                  <em style={{ width: `${(count / 186) * 100}%` }} />
                </i>
              </div>
              <div className="inventory-difference">
                <div>
                  <Icon name="warning" />
                  <span>
                    <b>2 piezas pendientes</b>
                    <small>Última ubicación teórica: B-01-3</small>
                  </span>
                </div>
                <button>Ver diferencias</button>
              </div>
              <button
                className="btn primary large full"
                disabled={count < 186}
                onClick={() => notify("Inventario cerrado y conciliado")}
              >
                <Icon name="check" /> Cerrar inventario
              </button>
            </div>
          )}
        </section>
        <aside className="panel inventory-history">
          <div className="internal-panel-head">
            <div>
              <h2>Inventarios recientes</h2>
              <p>Últimos conteos</p>
            </div>
          </div>
          {[
            ["INV-SCZ-00217", "20/11/2026", "Zona Custodia", "42 / 42", "Cuadrado"],
            ["INV-SCZ-00216", "18/11/2026", "Zona A", "86 / 87", "−1 faltante"],
            ["INV-SCZ-00215", "15/11/2026", "Todo el almacén", "214 / 214", "Cuadrado"],
            ["INV-SCZ-00214", "12/11/2026", "Zona Salidas", "38 / 38", "Cuadrado"],
          ].map((r) => (
            <div className="inventory-history-row" key={r[0]}>
              <span>
                <Icon name="inventory" />
              </span>
              <div>
                <b className="mono">{r[0]}</b>
                <small>
                  {r[1]} · {r[2]}
                </small>
              </div>
              <strong>{r[3]}</strong>
              <Status tone={r[4] === "Cuadrado" ? "green" : "red"}>{r[4]}</Status>
            </div>
          ))}
        </aside>
      </div>
    </>
  );
}

function LogOperationalTable({ page, notify }: { page: string; notify: (s: string) => void }) {
  const configs: Record<
    string,
    { title: string; tabs: string[]; headers: string[]; rows: string[][] }
  > = {
    consolidation: {
      title: "Contenedores abiertos",
      tabs: ["Abiertos", "Cerrados hoy"],
      headers: ["Contenedor", "Destino", "Piezas", "Peso", "Corte", "Estado"],
      rows: [
        ["SACA-SCZ-CBB-018", "Hub Cochabamba", "38", "126,4 kg", "16:40", "Abierto"],
        ["BULTO-SCZ-LPZ-009", "La Paz", "24", "84,2 kg", "18:00", "Abierto"],
        ["SACA-SCZ-SRE-014", "Sucre", "17", "52,8 kg", "20:00", "Abierto"],
      ],
    },
    dispatch: {
      title: "Despachos del día",
      tabs: ["Hoy", "Próximos", "Historial"],
      headers: ["Manifiesto", "Tramo", "Transportista", "Salida", "Contenedores", "Estado"],
      rows: [
        ["MAN-SCZ-00482", "SCZ → CBB", "Trans Copacabana", "18:00", "4", "Abierto"],
        ["MAN-SCZ-00481", "SCZ → LPZ", "Flota Bolívar", "20:30", "3", "Preparando"],
        ["MAN-SCZ-00479", "SCZ → SRE", "Trans Sucre", "08:00", "2", "En tránsito"],
      ],
    },
    reception: {
      title: "Manifiestos entrantes",
      tabs: ["Esperados", "En recepción", "Cerrados"],
      headers: ["Manifiesto", "Origen", "Llegada", "Esperado", "Recibido", "Diferencia"],
      rows: [
        ["MAN-CBB-00842", "Cochabamba", "11:30", "84 piezas", "82 piezas", "−2"],
        ["MAN-LPZ-00618", "La Paz", "14:20", "62 piezas", "—", "—"],
        ["MAN-SRE-00321", "Sucre", "16:45", "38 piezas", "—", "—"],
      ],
    },
    changes: {
      title: "Solicitudes del destinatario",
      tabs: ["Todas", "Pendientes", "Aplicadas"],
      headers: ["Guía", "Tipo", "Antes", "Después", "Canal", "Estado"],
      rows: [
        ["BCP-00012377", "Fecha", "21/11 mañana", "22/11 tarde", "WhatsApp", "Aplicada"],
        ["BCP-00012368", "Lugar", "Equipetrol", "Sucursal SCZ", "Web", "Pendiente"],
        ["BCP-00012342", "Persona", "Ana Flores", "Rosa Vaca", "WhatsApp", "Aplicada"],
      ],
    },
  };
  const config = configs[page] || configs.dispatch;
  return (
    <section className="panel operational-table">
      <div className="operational-tabs">
        {config.tabs.map((t, i) => (
          <button className={i === 0 ? "active" : ""} key={t}>
            {t}
            <span>{i === 0 ? 3 : ""}</span>
          </button>
        ))}
      </div>
      <div className="internal-filters">
        <div>
          <Icon name="search" size={19} />
          <input placeholder={`Buscar en ${config.title.toLowerCase()}`} />
        </div>
        <button>
          <Icon name="calendar_today" size={17} /> Hoy
        </button>
        <button>
          <Icon name="filter_list" size={17} /> Filtros
        </button>
      </div>
      <table className="internal-table">
        <thead>
          <tr>
            {config.headers.map((h) => (
              <th key={h}>{h}</th>
            ))}
            <th />
          </tr>
        </thead>
        <tbody>
          {config.rows.map((r, i) => (
            <tr key={r[0]}>
              {r.map((c, j) => (
                <td key={c}>
                  {j === 0 ? (
                    <b className="mono">{c}</b>
                  ) : j === r.length - 1 ? (
                    <Status
                      tone={
                        c.includes("Pendiente") || c.includes("Preparando")
                          ? "amber"
                          : c.includes("Abierto")
                            ? "blue"
                            : c.includes("−")
                              ? "red"
                              : "green"
                      }
                    >
                      {c}
                    </Status>
                  ) : (
                    c
                  )}
                </td>
              ))}
              <td>
                <button className="row-menu" onClick={() => notify(`${config.title}: ${r[0]}`)}>
                  <Icon name="more_vert" />
                </button>
              </td>
            </tr>
          ))}
        </tbody>
      </table>
    </section>
  );
}

function AirContent({ page, notify }: { page: string; notify: (s: string) => void }) {
  if (page === "acceptance") return <AirAcceptance notify={notify} />;
  if (page === "planning") return <AirLoadPlanning notify={notify} />;
  return <AirOperations page={page} notify={notify} />;
}

function AirAcceptance({ notify }: { notify: (message: string) => void }) {
  const [cargoType, setCargoType] = useState("Perecible");
  const [emitted, setEmitted] = useState(false);
  return (
    <div className="air-acceptance-layout">
      <section className="panel air-form">
        <div className="air-section-title">
          <span>1</span>
          <div>
            <h2>Expedidor y consignatario</h2>
            <p>Datos de facturación y contacto de llegada</p>
          </div>
        </div>
        <div className="form-grid">
          <Field label="Expedidor conocido" value="Frutícola del Oriente SRL" icon="verified" />
          <Field label="NIT" value="1028445218" />
          <Field label="Consignatario *" value="Mercados Andinos SA" />
          <Field label="CI / NIT *" value="2045187012" />
          <Field label="Celular *" value="+591 71234589" />
          <label className="field">
            <span>Aeropuerto destino *</span>
            <select defaultValue="LPB · El Alto">
              <option>LPB · El Alto</option>
              <option>VVI · Viru Viru</option>
              <option>CBB · Jorge Wilstermann</option>
            </select>
          </label>
        </div>
        <div className="air-section-title">
          <span>2</span>
          <div>
            <h2>Carga y manejo</h2>
            <p>La inspección es obligatoria antes de asignar el vuelo</p>
          </div>
        </div>
        <div className="air-cargo-types">
          {[
            ["package_2", "General"],
            ["ac_unit", "Perecible"],
            ["diamond", "Valores"],
            ["pets", "Animales vivos"],
          ].map((item) => (
            <button
              className={cargoType === item[1] ? "active" : ""}
              onClick={() => setCargoType(item[1])}
              key={item[1]}
            >
              <Icon name={item[0]} />
              {item[1]}
            </button>
          ))}
        </div>
        <div className="form-grid">
          <Field label="Naturaleza de mercancía *" value="Frutillas frescas refrigeradas" />
          <Field label="Cantidad de piezas *" value="4" type="number" />
          <Field label="Peso real (kg)" value="82,4" />
          <Field label="Dimensiones por pieza" value="60 × 40 × 35 cm" />
        </div>
        <div className="air-handling-chips">
          <button className="active">
            <Icon name="ac_unit" /> Refrigerar 2–8 °C
          </button>
          <button className="active">
            <Icon name="vertical_align_top" /> Este lado arriba
          </button>
          <button>
            <Icon name="wine_bar" /> Frágil
          </button>
        </div>
        <div className="air-flight-suggestion">
          <Icon name="flight_takeoff" />
          <div>
            <small>VUELO SUGERIDO</small>
            <b>OB 302 · VVI → LPB</b>
            <p>Hoy 18:40 · cierre de carga 16:40 · 340 kg disponibles</p>
          </div>
          <Status tone="green">Capacidad OK</Status>
        </div>
      </section>
      <aside className="panel air-acceptance-summary">
        <span className="eyebrow">RESUMEN DE ACEPTACIÓN</span>
        <h2>{emitted ? "930-12345675" : "Nueva AWB"}</h2>
        <div className="air-weight-summary">
          <p>
            <span>Piezas</span>
            <b>4</b>
          </p>
          <p>
            <span>Peso real</span>
            <b>82,4 kg</b>
          </p>
          <p>
            <span>Volumétrico</span>
            <b>67,2 kg</b>
          </p>
          <p className="chargeable">
            <span>Peso tarifable</span>
            <strong>82,4 kg</strong>
          </p>
        </div>
        <div className="air-price-breakdown">
          <p>
            <span>Flete aéreo</span>
            <b>Bs 535,60</b>
          </p>
          <p>
            <span>Manejo perecible</span>
            <b>Bs 68,00</b>
          </p>
          <p>
            <span>Seguro</span>
            <b>Bs 16,40</b>
          </p>
          <strong>
            <span>Total</span>
            <b>Bs 620,00</b>
          </strong>
        </div>
        <div className="air-security-warning">
          <Icon name="security" />
          <span>
            <b>Requiere inspección</b>
            <small>La AWB quedará bloqueada hasta su aprobación.</small>
          </span>
        </div>
        <button
          className="btn primary large full"
          onClick={() => {
            setEmitted(true);
            notify("AWB 930-12345675 emitida y enviada a inspección");
          }}
        >
          <Icon name={emitted ? "check_circle" : "print"} />
          {emitted ? "AWB emitida" : "Emitir AWB y etiquetas"}
        </button>
      </aside>
    </div>
  );
}

function AirLoadPlanning({ notify }: { notify: (message: string) => void }) {
  const [assigned, setAssigned] = useState(3);
  return (
    <>
      <section className="air-flight-hero">
        <div>
          <Icon name="flight" size={35} />
          <span>
            <small>VUELO SELECCIONADO</small>
            <h2>OB 302 · VVI → LPB</h2>
            <p>21/11/2026 · salida 18:40 · cierre en 01:24:18</p>
          </span>
        </div>
        <div className="air-capacity-bars">
          <p>
            <span>Peso confirmado</span>
            <b>1.260 / 1.600 kg</b>
          </p>
          <i>
            <em style={{ width: "78%" }} />
          </i>
          <p>
            <span>Volumen confirmado</span>
            <b>8,2 / 12,0 m³</b>
          </p>
          <i>
            <em style={{ width: "68%" }} />
          </i>
        </div>
      </section>
      <div className="air-planning-board">
        <section className="panel">
          <div className="internal-panel-head">
            <div>
              <h2>Disponible para asignar</h2>
              <p>AWB aceptadas y sacas interlínea</p>
            </div>
            <Status tone="orange">{5 - assigned} pendientes</Status>
          </div>
          {[
            ["930-12345675", "Perecible", "82,4 kg", "Prioridad alta"],
            ["BCP-S-000123", "Saca BC&Plus", "38,5 kg", "Interlínea"],
            ["930-12345682", "General", "126,0 kg", "Aceptada"],
          ]
            .slice(0, 5 - assigned)
            .map((item) => (
              <article className="air-load-card" key={item[0]}>
                <span>
                  <Icon name={item[1].includes("Saca") ? "inventory_2" : "package_2"} />
                </span>
                <div>
                  <b className="mono">{item[0]}</b>
                  <small>
                    {item[1]} · {item[2]}
                  </small>
                </div>
                <Status tone={item[3] === "Prioridad alta" ? "red" : "blue"}>{item[3]}</Status>
                <button onClick={() => setAssigned(Math.min(5, assigned + 1))}>
                  <Icon name="arrow_forward" />
                </button>
              </article>
            ))}
        </section>
        <section className="panel">
          <div className="internal-panel-head">
            <div>
              <h2>Asignadas al vuelo</h2>
              <p>{assigned} unidades · 1.260 kg</p>
            </div>
            <button onClick={() => notify("Plan de carga confirmado para OB 302")}>
              Confirmar plan
            </button>
          </div>
          {[
            ["930-12345661", "General", "420 kg"],
            ["930-12345668", "Valores", "84 kg"],
            ["BCP-S-000118", "Saca courrier", "52 kg"],
            ["930-12345670", "General", "286 kg"],
            ["930-12345672", "Perecible", "296 kg"],
          ]
            .slice(0, assigned)
            .map((item, index) => (
              <article className="air-load-card assigned" key={item[0]}>
                <span>{index + 1}</span>
                <div>
                  <b className="mono">{item[0]}</b>
                  <small>
                    {item[1]} · {item[2]}
                  </small>
                </div>
                <Icon name="drag_indicator" />
              </article>
            ))}
        </section>
      </div>
    </>
  );
}

function AirOperations({ page, notify }: { page: string; notify: (message: string) => void }) {
  const configs: Record<string, [string, string[], string[][]]> = {
    inspection: [
      "Cola de inspección",
      ["AWB", "Carga", "Método", "Inspector", "Resultado", "Estado"],
      [
        [
          "930-12345675",
          "Perecible · 4 piezas",
          "Rayos X",
          "Sofía Méndez",
          "Pendiente",
          "Bloqueada",
        ],
        ["930-12345672", "General · 2 piezas", "Rayos X", "Carlos Lima", "Aprobada", "Lista"],
        [
          "930-12345668",
          "Valores · 1 pieza",
          "Manual",
          "María Soliz",
          "Requiere apertura",
          "Retenida",
        ],
      ],
    ],
    flights: [
      "Programación de vuelos",
      ["Vuelo", "Ruta", "Salida", "Matrícula", "Capacidad", "Disponible", "Estado"],
      [
        ["OB 302", "VVI → LPB", "Hoy 18:40", "CP-3201", "1.600 kg", "340 kg", "Abierto"],
        ["OB 648", "VVI → CBB", "Hoy 20:15", "CP-3198", "1.240 kg", "580 kg", "Abierto"],
        ["OB 301", "LPB → VVI", "Mañana 07:20", "CP-3201", "1.600 kg", "1.120 kg", "Programado"],
      ],
    ],
    uld: [
      "ULD y pallets activos",
      ["ULD", "Tipo", "Vuelo", "Unidades", "Peso", "Precinto", "Estado"],
      [
        ["AKE-BCP-0012", "Contenedor", "OB 302", "12", "524 kg", "PR-88214", "Abierto"],
        ["PMC-BCP-0008", "Pallet", "OB 648", "8", "386 kg", "—", "En armado"],
      ],
    ],
    "air-manifests": [
      "Manifiestos de carga",
      ["Manifiesto", "Vuelo", "AWB", "Piezas", "Peso", "Emisión", "Estado"],
      [
        ["AIR-MAN-00482", "OB 302", "18", "42", "1.260 kg", "Hoy 16:30", "Borrador"],
        ["AIR-MAN-00481", "OB 648", "12", "28", "660 kg", "Hoy 17:00", "Abierto"],
      ],
    ],
    arrivals: [
      "Llegadas y entregas",
      ["Vuelo", "Ruta", "Arribo", "AWB", "Recibidas", "Diferencia", "Estado"],
      [
        ["OB 301", "LPB → VVI", "08:42", "14", "14", "0", "Recibido"],
        ["OB 641", "CBB → VVI", "11:20", "9", "8", "−1", "En recepción"],
      ],
    ],
  };
  const config = configs[page] || configs.flights;
  return (
    <>
      <div className="internal-kpi-grid four">
        <InternalKpi icon="flight" label="Vuelos hoy" value="8" change="6 a tiempo" tone="blue" />
        <InternalKpi
          icon="scale"
          label="Carga confirmada"
          value="4,8 t"
          change="78% capacidad"
          tone="green"
        />
        <InternalKpi
          icon="security"
          label="Por inspeccionar"
          value="3"
          change="1 prioritaria"
          tone="orange"
        />
        <InternalKpi
          icon="warning"
          label="Diferencias"
          value="1"
          change="Vuelo OB 641"
          tone="red"
        />
      </div>
      <section className="panel admin-catalog air-table">
        <div className="internal-panel-head">
          <div>
            <h2>{config[0]}</h2>
            <p>Operación de carga aérea doméstica</p>
          </div>
          <button onClick={() => notify("Registro aéreo creado")}>
            <Icon name="add" size={18} /> Nuevo
          </button>
        </div>
        <table className="internal-table">
          <thead>
            <tr>
              {config[1].map((header) => (
                <th key={header}>{header}</th>
              ))}
            </tr>
          </thead>
          <tbody>
            {config[2].map((row) => (
              <tr key={row[0]}>
                {row.map((cell, index) => (
                  <td key={cell}>
                    {index === row.length - 1 ? (
                      <Status
                        tone={
                          cell.includes("Bloq") || cell.includes("Reten")
                            ? "red"
                            : cell.includes("Pend") || cell.includes("recep")
                              ? "orange"
                              : "green"
                        }
                      >
                        {cell}
                      </Status>
                    ) : (
                      <b className={index === 0 ? "mono" : ""}>{cell}</b>
                    )}
                  </td>
                ))}
              </tr>
            ))}
          </tbody>
        </table>
      </section>
    </>
  );
}

function BoxContent({ page, notify }: { page: string; notify: (s: string) => void }) {
  if (page === "warehouse-receipt") return <BoxWarehouseReceipt notify={notify} />;
  if (page === "international") return <BoxShipments notify={notify} />;
  return <BoxOperations page={page} notify={notify} />;
}

function BoxWarehouseReceipt({ notify }: { notify: (message: string) => void }) {
  const [received, setReceived] = useState(false);
  return (
    <div className="box-receipt-layout">
      <section className="panel box-scan-workspace">
        <div className="box-location-bar">
          <span>
            <Icon name="location_on" /> Warehouse Miami · Doral, FL
          </span>
          <Status tone="green">Balanza conectada</Status>
        </div>
        <div className="box-tracking-scan">
          <small>ESCANEA EL TRACKING DE LA TIENDA</small>
          <div>
            <Icon name="qr_code_scanner" size={34} />
            <input defaultValue="1Z999AA10123456784" />
            <button>Buscar</button>
          </div>
        </div>
        <div className="box-customer-match">
          <span className="box-avatar">XP</span>
          <div>
            <small>PREALERTA ENCONTRADA</small>
            <h2>Ximena Paz · BOX1234</h2>
            <p>Amazon · Tablet Samsung Galaxy Tab A9 · USD 179,99</p>
          </div>
          <Status tone="green">Identificado</Status>
        </div>
        <div className="box-measurement">
          <article>
            <Icon name="scale" />
            <span>
              <small>PESO REAL</small>
              <strong>0,8 kg</strong>
              <em>Leído de balanza</em>
            </span>
          </article>
          <article>
            <Icon name="straighten" />
            <span>
              <small>DIMENSIONES</small>
              <strong>30 × 25 × 10 cm</strong>
              <em>Medición manual</em>
            </span>
          </article>
          <article className="chargeable">
            <Icon name="calculate" />
            <span>
              <small>PESO COBRABLE</small>
              <strong>1,5 kg</strong>
              <em>Mayor entre real y volumétrico</em>
            </span>
          </article>
        </div>
        <div className="box-photo-capture">
          <button>
            <Icon name="add_a_photo" size={30} />
            <b>Foto del paquete</b>
            <small>Obligatoria</small>
          </button>
          <button>
            <Icon name="document_scanner" size={30} />
            <b>Foto de la etiqueta</b>
            <small>Obligatoria</small>
          </button>
        </div>
      </section>
      <aside className="panel box-price-summary">
        <span className="eyebrow">RECEPCIÓN EN MIAMI</span>
        <h2>{received ? "UBB-B00000001" : "Paquete identificado"}</h2>
        <div className="box-category">
          <Icon name="devices" />
          <span>
            <b>Electrónicos</b>
            <small>Requiere foto y protección reforzada</small>
          </span>
        </div>
        <div className="box-amount">
          <small>TARIFA APLICADA</small>
          <strong>USD 45,00</strong>
          <span>Bs 313,20 · TC 6,96</span>
          <p>USD 30/kg · redondeo a 0,5 kg</p>
        </div>
        <div className="box-client-message">
          <Icon name="chat" />
          <p>
            “Tu paquete de Amazon llegó a Miami: 1,5 kg · USD 45. Te avisaremos cuando salga hacia
            Bolivia.”
          </p>
        </div>
        <button
          className="btn primary large full"
          onClick={() => {
            setReceived(true);
            notify("Paquete UBB-B00000001 recibido y cliente notificado");
          }}
        >
          <Icon name={received ? "check_circle" : "print"} />
          {received ? "Paquete recibido" : "Recibir e imprimir sticker"}
        </button>
      </aside>
    </div>
  );
}

function BoxShipments({ notify }: { notify: (message: string) => void }) {
  const [state, setState] = useState(1);
  const states = ["Abierto", "Salió de Miami", "En aduana", "Liberado", "Recibido en Santa Cruz"];
  return (
    <div className="box-shipment-layout">
      <section className="panel box-shipment-list">
        <div className="internal-panel-head">
          <div>
            <h2>Embarques internacionales</h2>
            <p>3 activos · 1 pendiente de documentos</p>
          </div>
        </div>
        {[
          ["UBB-EMB-0001", "Equipaje", "42", "186 kg", "En tránsito"],
          ["UBB-EMB-0002", "Carga aérea", "68", "420 kg", "Abierto"],
          ["UBB-EMB-0003", "Marítimo", "124", "1.840 kg", "En aduana"],
        ].map((item, index) => (
          <button className={index === 0 ? "active" : ""} key={item[0]}>
            <span>
              <Icon name={item[1] === "Marítimo" ? "directions_boat" : "flight"} />
            </span>
            <div>
              <b className="mono">{item[0]}</b>
              <small>
                {item[1]} · {item[2]} paquetes · {item[3]}
              </small>
            </div>
            <Status tone={index === 0 ? "blue" : index === 1 ? "orange" : "purple"}>
              {item[4]}
            </Status>
          </button>
        ))}
      </section>
      <section className="panel box-shipment-detail">
        <div className="box-shipment-head">
          <div>
            <span className="eyebrow">EMBARQUE INTERNACIONAL</span>
            <h2 className="mono">UBB-EMB-0001</h2>
            <p>Modalidad equipaje · Agencia Despachante Oriente</p>
          </div>
          <button className="btn secondary">
            <Icon name="print" /> Manifiesto
          </button>
        </div>
        <div className="box-journey">
          {states.map((item, index) => (
            <div className={index < state ? "done" : index === state ? "active" : ""} key={item}>
              <span>{index < state ? <Icon name="check" size={15} /> : index + 1}</span>
              <b>{item}</b>
              {index < state && <small>21/11 · 08:{12 + index * 9}</small>}
            </div>
          ))}
        </div>
        <div className="box-document-grid">
          {[
            ["description", "Guía aérea / documento", "Cargado", "green"],
            ["receipt_long", "Facturas de compra", "42 de 42", "green"],
            ["gavel", "DUI de importación", "Pendiente", "orange"],
            ["inventory_2", "Manifiesto", "Generado", "green"],
          ].map((document) => (
            <article key={document[1]}>
              <Icon name={document[0]} />
              <span>
                <b>{document[1]}</b>
                <small>{document[2]}</small>
              </span>
              <Status tone={document[3]}>{document[2]}</Status>
            </article>
          ))}
        </div>
        <button
          className="btn primary large"
          disabled={state === states.length - 1}
          onClick={() => {
            setState(Math.min(states.length - 1, state + 1));
            notify(`Embarque actualizado: ${states[Math.min(states.length - 1, state + 1)]}`);
          }}
        >
          <Icon name="arrow_forward" /> Avanzar a “{states[Math.min(states.length - 1, state + 1)]}”
        </button>
      </section>
    </div>
  );
}

function BoxOperations({ page, notify }: { page: string; notify: (message: string) => void }) {
  const configs: Record<string, [string, string[], string[][]]> = {
    unidentified: [
      "Paquetes sin identificar",
      ["Tracking", "Etiqueta", "Peso", "Recibido", "Antigüedad", "Estado"],
      [
        ["940011189922385", "J. PEREZ", "1,2 kg", "14/11", "7 días", "Urgente"],
        ["TBA325814701", "M. ROJAS", "0,8 kg", "18/11", "3 días", "Buscando cliente"],
      ],
    ],
    "box-arrival": [
      "Llegada, cobro y entrega",
      ["Paquete", "Casillero", "Cliente", "Importe", "Destino", "Estado"],
      [
        ["UBB-B00000001", "BOX1234", "Ximena Paz", "USD 45,00", "Cochabamba", "Listo para retirar"],
        ["UBB-B00000002", "BOX0872", "Mario Pérez", "USD 62,50", "Santa Cruz", "Pendiente de pago"],
      ],
    ],
    interior: [
      "Envíos al interior",
      ["Solicitud", "Paquete", "Courrier", "Ciudad", "Guía local", "Estado"],
      [
        ["INT-00082", "UBB-B00000001", "BC&Plus", "Cochabamba", "BCP-00012544", "Aceptado"],
        ["INT-00083", "UBB-B00000007", "BC&Plus", "La Paz", "—", "Solicitado"],
      ],
    ],
    lockers: [
      "Casilleros activos",
      ["Casillero", "Cliente", "Ciudad", "Tarifa", "Paquetes mes", "Estado"],
      [
        ["BOX1234", "Ximena Paz", "Cochabamba", "USD 30/kg", "3", "Activo"],
        ["BOX0872", "Mario Pérez", "Santa Cruz", "USD 28/kg", "5", "Activo"],
      ],
    ],
    "box-rates": [
      "Tarifas y tipo de cambio",
      ["Tarifa", "Modalidad", "Precio", "Cobrable", "Mínimo", "Estado"],
      [
        ["Miami estándar", "Aéreo", "USD 30/kg", "Mayor real/vol.", "USD 15", "Activa"],
        ["Miami marítimo", "Marítimo", "USD 12/kg", "Peso real", "USD 40", "Activa"],
      ],
    ],
  };
  const config = configs[page] || configs.lockers;
  return (
    <>
      <div className="internal-kpi-grid four">
        <InternalKpi icon="inventory_2" label="En Miami" value="286" change="+42 hoy" tone="blue" />
        <InternalKpi
          icon="flight"
          label="En tránsito"
          value="3"
          change="234 paquetes"
          tone="purple"
        />
        <InternalKpi
          icon="payments"
          label="Por cobrar"
          value="USD 8.4K"
          change="TC 6,96"
          tone="orange"
        />
        <InternalKpi icon="help" label="Sin identificar" value="2" change="1 urgente" tone="red" />
      </div>
      <section className="panel admin-catalog box-table">
        <div className="internal-panel-head">
          <div>
            <h2>{config[0]}</h2>
            <p>Operación de casillero internacional</p>
          </div>
          <button onClick={() => notify("Nuevo registro de StageBOX")}>
            <Icon name="add" size={18} /> Nuevo
          </button>
        </div>
        <table className="internal-table">
          <thead>
            <tr>
              {config[1].map((header) => (
                <th key={header}>{header}</th>
              ))}
            </tr>
          </thead>
          <tbody>
            {config[2].map((row) => (
              <tr key={row[0]}>
                {row.map((cell, index) => (
                  <td key={cell}>
                    {index === row.length - 1 ? (
                      <Status
                        tone={
                          cell.includes("Urg")
                            ? "red"
                            : cell.includes("Pend") || cell.includes("Solic")
                              ? "orange"
                              : "green"
                        }
                      >
                        {cell}
                      </Status>
                    ) : (
                      <b className={index === 0 ? "mono" : ""}>{cell}</b>
                    )}
                  </td>
                ))}
              </tr>
            ))}
          </tbody>
        </table>
      </section>
    </>
  );
}

function AdminContent({ page, notify }: { page: string; notify: (s: string) => void }) {
  if (page === "dashboard") return <AdminDashboard />;
  if (page === "company") return <CompanySettings notify={notify} />;
  if (page === "storage") return <StorageLocations notify={notify} />;
  if (page === "vehicles") return <VehicleManagement notify={notify} />;
  if (page === "office") return <OfficeAttention notify={notify} />;
  if (page === "services") return <ServiceManagement notify={notify} />;
  if (page === "rates") return <RatesEditor />;
  if (page === "cash") return <CashControl notify={notify} />;
  if (page === "billing") return <ElectronicInvoicesAdmin notify={notify} />;
  if (page === "notifications") return <NotificationTemplates />;
  if (page === "reports") return <Reports />;
  return <AdminCatalog page={page} notify={notify} />;
}

function AdminDashboard() {
  return (
    <>
      <div className="internal-kpi-grid four">
        <InternalKpi
          icon="package_2"
          label="Envíos este mes"
          value="12.842"
          change="+14,2% vs. octubre"
          tone="blue"
        />
        <InternalKpi
          icon="payments"
          label="Ventas"
          value="Bs 684K"
          change="+9,8% vs. octubre"
          tone="green"
        />
        <InternalKpi
          icon="schedule"
          label="Entrega a tiempo"
          value="94,6%"
          change="+1,4 puntos"
          tone="green"
        />
        <InternalKpi
          icon="star"
          label="Calificación"
          value="4,7"
          change="1.842 respuestas"
          tone="orange"
        />
      </div>
      <div className="admin-chart-grid">
        <section className="panel chart-panel">
          <div className="internal-panel-head">
            <div>
              <h2>Envíos y ventas</h2>
              <p>Últimos 30 días comparados con el período anterior</p>
            </div>
            <button>
              Envíos <Icon name="expand_more" size={17} />
            </button>
          </div>
          <div className="line-chart">
            <div className="chart-y">
              <span>600</span>
              <span>400</span>
              <span>200</span>
              <span>0</span>
            </div>
            <svg viewBox="0 0 700 230" preserveAspectRatio="none">
              <path
                d="M0,190 C70,175 90,145 145,154 S240,110 290,128 S390,64 435,92 S520,55 570,75 S650,22 700,38"
                className="area"
              />
              <path
                d="M0,190 C70,175 90,145 145,154 S240,110 290,128 S390,64 435,92 S520,55 570,75 S650,22 700,38"
                className="main-line"
              />
              <path
                d="M0,205 C80,195 110,175 160,180 S250,150 320,158 S410,112 470,128 S570,90 700,96"
                className="compare-line"
              />
            </svg>
            <div className="chart-x">
              <span>01 Nov</span>
              <span>08 Nov</span>
              <span>15 Nov</span>
              <span>22 Nov</span>
              <span>Hoy</span>
            </div>
          </div>
        </section>
        <section className="panel branch-ranking">
          <div className="internal-panel-head">
            <div>
              <h2>Entrega a tiempo</h2>
              <p>Por sucursal</p>
            </div>
          </div>
          {[
            ["Santa Cruz", "97,2%"],
            ["La Paz", "95,8%"],
            ["Sucre", "94,1%"],
            ["Cochabamba", "92,6%"],
            ["El Alto", "89,4%"],
          ].map((b, i) => (
            <div key={b[0]}>
              <span>{i + 1}</span>
              <b>{b[0]}</b>
              <i>
                <em style={{ width: b[1] }} />
              </i>
              <strong>{b[1]}</strong>
            </div>
          ))}
        </section>
      </div>
      <div className="admin-bottom-grid">
        <section className="panel reasons-chart">
          <div className="internal-panel-head">
            <div>
              <h2>Motivos de entrega fallida</h2>
              <p>Este mes · 486 intentos</p>
            </div>
          </div>
          {[
            ["Destinatario ausente", "38%"],
            ["Dirección incorrecta", "22%"],
            ["No paga COD", "17%"],
            ["Local cerrado", "14%"],
            ["Rechazo", "9%"],
          ].map((r) => (
            <div key={r[0]}>
              <span>{r[0]}</span>
              <i>
                <em style={{ width: r[1] }} />
              </i>
              <b>{r[1]}</b>
            </div>
          ))}
        </section>
        <section className="panel top-clients">
          <div className="internal-panel-head">
            <div>
              <h2>Clientes con mayor volumen</h2>
              <p>Envíos del mes</p>
            </div>
            <button>Ver todos</button>
          </div>
          {[
            ["Tienda Kantuta SRL", "1.284", "Bs 62.400"],
            ["Comercial Andina", "982", "Bs 48.210"],
            ["Farmacia Vida", "746", "Bs 36.850"],
            ["Textiles Oriente", "621", "Bs 29.680"],
          ].map((c, i) => (
            <div key={c[0]}>
              <span>{i + 1}</span>
              <b>{c[0]}</b>
              <small>{c[1]} envíos</small>
              <strong>{c[2]}</strong>
            </div>
          ))}
        </section>
      </div>
    </>
  );
}

function StorageLocations({ notify }: { notify: (s: string) => void }) {
  const [selected, setSelected] = useState("A-03-2");
  const [showForm, setShowForm] = useState(false);
  const locations = [
    ["A-01-1", "8 / 12", "normal"],
    ["A-01-2", "12 / 12", "full"],
    ["A-01-3", "4 / 12", "normal"],
    ["A-02-1", "10 / 12", "normal"],
    ["A-02-2", "7 / 12", "normal"],
    ["A-02-3", "0 / 12", "empty"],
    ["A-03-1", "11 / 12", "normal"],
    ["A-03-2", "9 / 12", "selected"],
    ["A-03-3", "6 / 12", "normal"],
    ["A-04-1", "12 / 12", "full"],
    ["A-04-2", "3 / 12", "normal"],
    ["A-04-3", "0 / 12", "empty"],
  ];
  return (
    <div className="storage-layout">
      <aside className="panel storage-tree">
        <div className="internal-panel-head">
          <div>
            <h2>Red de almacenes</h2>
            <p>7 almacenes activos</p>
          </div>
          <button onClick={() => setShowForm(true)}>
            <Icon name="add" size={18} />
          </button>
        </div>
        <div className="storage-search">
          <Icon name="search" size={18} />
          <input placeholder="Buscar ubicación" />
        </div>
        <div className="tree-branch open">
          <button>
            <Icon name="expand_more" size={18} />
            <span>
              <Icon name="warehouse" size={19} />
            </span>
            <div>
              <b>SCZ · Almacén principal</b>
              <small>186 piezas · 48 ubicaciones</small>
            </div>
          </button>
          <div>
            <button className="active">
              <span className="zone-dot blue" />
              <div>
                <b>Zona A · Clasificación</b>
                <small>Estantes A-01 a A-04</small>
              </div>
              <strong>82</strong>
            </button>
            <button>
              <span className="zone-dot orange" />
              <div>
                <b>Zona B · Tránsito</b>
                <small>Estantes B-01 a B-05</small>
              </div>
              <strong>64</strong>
            </button>
            <button>
              <span className="zone-dot purple" />
              <div>
                <b>Zona C · Custodia</b>
                <small>Jaulas C-01 a C-03</small>
              </div>
              <strong>24</strong>
            </button>
            <button>
              <span className="zone-dot green" />
              <div>
                <b>Zona Salidas</b>
                <small>Andenes S-01 a S-06</small>
              </div>
              <strong>16</strong>
            </button>
          </div>
        </div>
        {["CBB · Hub principal", "LPZ · Almacén central", "EAL · Almacén operativo"].map((w) => (
          <div className="tree-branch" key={w}>
            <button>
              <Icon name="chevron_right" size={18} />
              <span>
                <Icon name="warehouse" size={19} />
              </span>
              <div>
                <b>{w}</b>
                <small>Ubicaciones configuradas</small>
              </div>
            </button>
          </div>
        ))}
      </aside>
      <section className="panel storage-map-panel">
        <div className="storage-map-head">
          <div>
            <span className="eyebrow">SCZ · ALMACÉN PRINCIPAL</span>
            <h2>Zona A · Clasificación</h2>
            <p>4 estantes · 12 ubicaciones · capacidad para 144 piezas</p>
          </div>
          <div className="storage-legend">
            <span>
              <i className="empty" />
              Vacía
            </span>
            <span>
              <i />
              Disponible
            </span>
            <span>
              <i className="full" />
              Completa
            </span>
          </div>
          <button className="btn secondary" onClick={() => setShowForm(true)}>
            <Icon name="add" /> Nueva ubicación
          </button>
        </div>
        <div className="rack-map">
          {["A-01", "A-02", "A-03", "A-04"].map((rack, rackIndex) => (
            <div className="rack" key={rack}>
              <b>{rack}</b>
              <div>
                {locations
                  .slice(rackIndex * 3, rackIndex * 3 + 3)
                  .reverse()
                  .map((loc, index) => (
                    <button
                      className={`${loc[2]} ${selected === loc[0] ? "active" : ""}`}
                      onClick={() => setSelected(loc[0])}
                      key={loc[0]}
                    >
                      <span>Nivel {3 - index}</span>
                      <strong>{loc[0]}</strong>
                      <small>{loc[1]} piezas</small>
                    </button>
                  ))}
              </div>
            </div>
          ))}
          <div className="warehouse-aisle">
            <Icon name="forklift" />
            <span>PASILLO PRINCIPAL · 3,5 m</span>
            <Icon name="arrow_forward" />
          </div>
        </div>
        <div className="storage-capacity">
          <div>
            <span>Ocupación de Zona A</span>
            <strong>82 de 144 piezas · 57%</strong>
          </div>
          <i>
            <em style={{ width: "57%" }} />
          </i>
        </div>
      </section>
      <aside className="panel location-detail">
        <div className="detail-panel-head">
          <div>
            <span className="eyebrow">UBICACIÓN</span>
            <h2 className="mono">{selected}</h2>
            <Status tone="green">Activa</Status>
          </div>
          <button>
            <Icon name="more_vert" />
          </button>
        </div>
        <div className="location-barcode">
          <Icon name="qr_code_2" size={90} />
          <b className="mono">{selected}</b>
          <button>
            <Icon name="print" size={17} /> Imprimir etiqueta
          </button>
        </div>
        <div className="location-properties">
          <p>
            <span>Almacén</span>
            <b>SCZ · Principal</b>
          </p>
          <p>
            <span>Zona</span>
            <b>A · Clasificación</b>
          </p>
          <p>
            <span>Estante y nivel</span>
            <b>Estante 03 · Nivel 2</b>
          </p>
          <p>
            <span>Capacidad</span>
            <b>12 piezas · 250 kg</b>
          </p>
          <p>
            <span>Contenido actual</span>
            <b>9 piezas · 148 kg</b>
          </p>
        </div>
        <div className="location-content-head">
          <h3>Piezas ubicadas</h3>
          <button>Ver las 9</button>
        </div>
        {["BCP-00012344-1/1", "BCP-00012340-2/2", "BCP-00012340-1/2"].map((p) => (
          <div className="location-piece" key={p}>
            <Icon name="package_2" size={18} />
            <b className="mono">{p}</b>
            <Icon name="chevron_right" size={18} />
          </div>
        ))}
        <button
          className="btn secondary full"
          onClick={() => notify(`${selected} abierta para inventario`)}
        >
          <Icon name="inventory" /> Inventariar ubicación
        </button>
      </aside>
      {showForm && (
        <div className="storage-modal-backdrop">
          <div className="storage-modal">
            <div>
              <span>
                <Icon name="shelves" />
              </span>
              <div>
                <h2>Nueva ubicación</h2>
                <p>Crea una posición identificable mediante código y etiqueta.</p>
              </div>
              <button onClick={() => setShowForm(false)}>
                <Icon name="close" />
              </button>
            </div>
            <div className="form-grid">
              <label className="field">
                <span>Almacén *</span>
                <select>
                  <option>SCZ · Almacén principal</option>
                </select>
              </label>
              <label className="field">
                <span>Zona *</span>
                <select>
                  <option>A · Clasificación</option>
                </select>
              </label>
              <Field label="Código de estante *" value="A-05" />
              <Field label="Nivel *" value="1" type="number" />
              <Field label="Capacidad en piezas" value="12" type="number" />
              <Field label="Capacidad en kg" value="250" type="number" />
            </div>
            <label className="default-address-check">
              <input type="checkbox" defaultChecked /> Ubicación activa y disponible para lecturas
            </label>
            <div className="new-address-actions">
              <button className="btn tertiary" onClick={() => setShowForm(false)}>
                Cancelar
              </button>
              <button
                className="btn primary"
                onClick={() => {
                  setShowForm(false);
                  notify("Ubicación A-05-1 creada");
                }}
              >
                Crear ubicación
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}

function VehicleManagement({ notify }: { notify: (s: string) => void }) {
  const [selected, setSelected] = useState(0);
  const [assigning, setAssigning] = useState(false);
  const vehicles = [
    {
      plate: "2345-KLM",
      type: "Moto",
      branch: "SCZ",
      weight: "35 kg",
      volume: "0,18 m³",
      driver: "Juan Mamani",
      use: "22 / 35 kg",
      percent: "63%",
      status: "En ruta",
      icon: "two_wheeler",
    },
    {
      plate: "3456-PQR",
      type: "Furgón",
      branch: "SCZ",
      weight: "850 kg",
      volume: "6,5 m³",
      driver: "Luis Choque",
      use: "510 / 850 kg",
      percent: "60%",
      status: "En ruta",
      icon: "airport_shuttle",
    },
    {
      plate: "5681-ASD",
      type: "Camioneta",
      branch: "LPZ",
      weight: "650 kg",
      volume: "3,8 m³",
      driver: "Sin asignar",
      use: "0 / 650 kg",
      percent: "0%",
      status: "Disponible",
      icon: "local_shipping",
    },
    {
      plate: "4421-RTY",
      type: "Moto",
      branch: "LPZ",
      weight: "30 kg",
      volume: "0,15 m³",
      driver: "María Vaca",
      use: "18 / 30 kg",
      percent: "60%",
      status: "En ruta",
      icon: "two_wheeler",
    },
  ];
  const current = vehicles[selected];
  return (
    <div className="vehicle-management">
      <div className="internal-kpi-grid four">
        <InternalKpi
          icon="directions_car"
          label="Vehículos activos"
          value="18"
          change="14 en operación"
        />
        <InternalKpi
          icon="scale"
          label="Capacidad total"
          value="8,4 t"
          change="62% ocupada"
          tone="purple"
        />
        <InternalKpi
          icon="deployed_code"
          label="Volumen total"
          value="48,2 m³"
          change="29,6 m³ utilizados"
          tone="blue"
        />
        <InternalKpi
          icon="person_off"
          label="Sin asignar"
          value="2"
          change="Disponibles para ruta"
          tone="orange"
        />
      </div>
      <div className="vehicle-grid">
        <section className="panel vehicle-list">
          <div className="internal-filters">
            <div>
              <Icon name="search" size={18} />
              <input placeholder="Buscar placa o mensajero" />
            </div>
            <button>
              <Icon name="filter_list" size={17} />
              Filtros
            </button>
          </div>
          {vehicles.map((v, i) => (
            <button
              className={selected === i ? "active" : ""}
              onClick={() => setSelected(i)}
              key={v.plate}
            >
              <span>
                <Icon name={v.icon} />
              </span>
              <div>
                <b>
                  {v.type} · <span className="mono">{v.plate}</span>
                </b>
                <small>
                  {v.branch} · {v.driver}
                </small>
                <i>
                  <em style={{ width: v.percent }} />
                </i>
              </div>
              <Status tone={v.status === "Disponible" ? "green" : "blue"}>{v.status}</Status>
            </button>
          ))}
        </section>
        <section className="panel vehicle-detail">
          <div className="vehicle-hero">
            <span>
              <Icon name={current.icon} size={34} />
            </span>
            <div>
              <small>VEHÍCULO</small>
              <h2>
                {current.type} · <span className="mono">{current.plate}</span>
              </h2>
              <p>Sucursal {current.branch} · Operativo</p>
            </div>
            <Status tone="green">Documentos vigentes</Status>
          </div>
          <div className="capacity-cards">
            <article>
              <span>
                <Icon name="scale" />
              </span>
              <div>
                <small>CAPACIDAD DE PESO</small>
                <strong>{current.weight}</strong>
                <p>Carga actual: {current.use}</p>
                <i>
                  <em style={{ width: current.percent }} />
                </i>
              </div>
            </article>
            <article>
              <span>
                <Icon name="deployed_code" />
              </span>
              <div>
                <small>CAPACIDAD DE VOLUMEN</small>
                <strong>{current.volume}</strong>
                <p>Calculado por espacio útil</p>
                <i>
                  <em style={{ width: current.percent }} />
                </i>
              </div>
            </article>
          </div>
          <div className="vehicle-assignment">
            <div>
              <span className="driver-avatar">
                {current.driver === "Sin asignar"
                  ? "—"
                  : current.driver
                      .split(" ")
                      .map((x) => x[0])
                      .join("")}
              </span>
              <div>
                <small>MENSAJERO ASIGNADO</small>
                <b>{current.driver}</b>
                <p>
                  {current.driver === "Sin asignar"
                    ? "Disponible para una nueva asignación"
                    : "Asignado hoy desde las 07:45"}
                </p>
              </div>
            </div>
            <button className="btn primary" onClick={() => setAssigning(true)}>
              <Icon name="person_add" />
              {current.driver === "Sin asignar" ? "Asignar mensajero" : "Cambiar asignación"}
            </button>
          </div>
          <h3>Asignaciones recientes</h3>
          <table className="internal-table">
            <thead>
              <tr>
                <th>Fecha</th>
                <th>Mensajero</th>
                <th>Jornada</th>
                <th>Carga máxima</th>
                <th>Resultado</th>
              </tr>
            </thead>
            <tbody>
              {[
                ["21/11/2026", current.driver, "07:45–En curso", current.weight, "En ruta"],
                ["20/11/2026", "Andrés Ríos", "08:02–18:24", current.weight, "Cerrada"],
                ["19/11/2026", current.driver, "07:58–17:46", current.weight, "Cerrada"],
              ].map((r) => (
                <tr key={r[0]}>
                  {r.map((c, i) => (
                    <td key={c}>{i === 1 ? <b>{c}</b> : c}</td>
                  ))}
                </tr>
              ))}
            </tbody>
          </table>
        </section>
      </div>
      {assigning && (
        <div className="storage-modal-backdrop">
          <div className="storage-modal assignment-modal">
            <div>
              <span>
                <Icon name="person_add" />
              </span>
              <div>
                <h2>Asignar mensajero</h2>
                <p>
                  {current.type} · {current.plate} · capacidad {current.weight}
                </p>
              </div>
              <button onClick={() => setAssigning(false)}>
                <Icon name="close" />
              </button>
            </div>
            {[
              ["JM", "Juan Mamani", "Disponible · Zona Z07", "Moto y camioneta"],
              ["AR", "Andrés Ríos", "Disponible · Zona Z05", "Moto y camioneta"],
              ["MV", "María Vaca", "En jornada · finaliza 18:00", "Moto"],
            ].map((d, i) => (
              <label className="driver-assignment-option" key={d[1]}>
                <input type="radio" name="driver" defaultChecked={i === 0} />
                <span>{d[0]}</span>
                <div>
                  <b>{d[1]}</b>
                  <small>
                    {d[2]} · {d[3]}
                  </small>
                </div>
              </label>
            ))}
            <div className="new-address-actions">
              <button className="btn tertiary" onClick={() => setAssigning(false)}>
                Cancelar
              </button>
              <button
                className="btn primary"
                onClick={() => {
                  setAssigning(false);
                  notify(`Mensajero asignado a ${current.plate}`);
                }}
              >
                Confirmar asignación
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}

function OfficeAttention({ notify }: { notify: (s: string) => void }) {
  const [mode, setMode] = useState<"guide" | "delivery">("guide");
  const [done, setDone] = useState(false);
  if (done)
    return (
      <div className="office-success">
        <span>
          <Icon name="check_circle" size={48} />
        </span>
        <h2>{mode === "guide" ? "Guía creada en mostrador" : "Entrega en oficina registrada"}</h2>
        <p>
          {mode === "guide"
            ? "BCP-00012402 · Recojo registrado en sucursal"
            : "BCP-00012284 entregada a Marco Quispe"}
        </p>
        <button className="btn primary" onClick={() => setDone(false)}>
          Nueva atención
        </button>
      </div>
    );
  return (
    <div className="office-attention">
      <div className="office-mode">
        <button className={mode === "guide" ? "active" : ""} onClick={() => setMode("guide")}>
          <span>
            <Icon name="add_box" />
          </span>
          <div>
            <b>Crear guía rápida</b>
            <p>Recibir correspondencia del público</p>
          </div>
        </button>
        <button className={mode === "delivery" ? "active" : ""} onClick={() => setMode("delivery")}>
          <span>
            <Icon name="inventory" />
          </span>
          <div>
            <b>Entregar en oficina</b>
            <p>Buscar y entregar al destinatario</p>
          </div>
        </button>
      </div>
      {mode === "guide" ? (
        <div className="office-workspace">
          <section className="panel office-form">
            <div className="office-step-title">
              <span>1</span>
              <div>
                <h2>Identificar al remitente</h2>
                <p>La llave de persona es su CI; para corporativo es el NIT.</p>
              </div>
            </div>
            <div className="office-id-search">
              <select>
                <option>Carnet de identidad</option>
                <option>NIT corporativo</option>
              </select>
              <input defaultValue="6543210 LP" />
              <button>
                <Icon name="search" />
                Buscar
              </button>
            </div>
            <div className="found-customer">
              <span>MQ</span>
              <div>
                <b>Marco Quispe</b>
                <p>CI 6543210 LP · Cliente persona · Contado</p>
              </div>
              <Status tone="green">Encontrado</Status>
            </div>
            <div className="office-step-title">
              <span>2</span>
              <div>
                <h2>Datos del envío</h2>
                <p>Registro compacto para atención rápida.</p>
              </div>
            </div>
            <div className="form-grid">
              <Field label="Destinatario *" value="Ana Flores" />
              <Field label="Celular *" value="+591 76543298" />
              <Field label="Ciudad destino *" value="Santa Cruz" />
              <Field label="Dirección *" value="Calle Los Pinos 245" />
              <label className="field">
                <span>Tipo</span>
                <select>
                  <option>Sobre</option>
                  <option>Paquete</option>
                </select>
              </label>
              <Field label="Peso kg *" value="0.3" />
            </div>
            <div className="office-tariff">
              <span>
                <Icon name="mail" />
              </span>
              <div>
                <b>Sobre · Estándar</b>
                <p>Sin dimensiones · llega viernes 22</p>
              </div>
              <strong>Bs 32,00</strong>
            </div>
            <button
              className="btn primary large full"
              onClick={() => {
                setDone(true);
                notify("Guía rápida creada");
              }}
            >
              <Icon name="print" /> Crear guía e imprimir etiqueta
            </button>
          </section>
          <aside className="office-session">
            <span>
              <Icon name="support_agent" />
            </span>
            <h3>Atención en oficina</h3>
            <p>Operadora: Ana Suárez</p>
            <p>Sucursal: La Paz Central</p>
            <p>Caja abierta: Bs 420,00</p>
            <hr />
            <b>Atendidos hoy</b>
            <strong>18</strong>
            <small>Tiempo promedio: 3 min 12 s</small>
          </aside>
        </div>
      ) : (
        <div className="office-workspace">
          <section className="panel office-form">
            <div className="office-step-title">
              <span>
                <Icon name="search" />
              </span>
              <div>
                <h2>Buscar envío para entrega</h2>
                <p>Usa la guía o el carnet del destinatario.</p>
              </div>
            </div>
            <div className="office-id-search">
              <select>
                <option>Número de guía</option>
                <option>Carnet destinatario</option>
              </select>
              <input defaultValue="BCP-00012284" />
              <button>
                <Icon name="search" />
                Buscar
              </button>
            </div>
            <div className="office-delivery-card">
              <div>
                <span>
                  <Icon name="package_2" />
                </span>
                <div>
                  <b className="mono">BCP-00012284</b>
                  <p>Destinatario: Marco Quispe · CI 6543210 LP</p>
                  <small>1 sobre · Retiro en La Paz Central</small>
                </div>
                <Status tone="blue">En oficina</Status>
              </div>
              <div>
                <p>
                  <span>Remitente</span>
                  <b>Tienda Kantuta SRL</b>
                </p>
                <p>
                  <span>Monto pendiente</span>
                  <b>Bs 0,00</b>
                </p>
              </div>
            </div>
            <div className="form-grid">
              <Field label="CI presentado *" value="6543210 LP" />
              <Field label="Nombre de quien recibe *" value="Marco Quispe" />
            </div>
            <div className="office-evidence">
              <button>
                <Icon name="photo_camera" /> Foto del receptor
              </button>
              <button>
                <Icon name="draw" /> Capturar firma
              </button>
            </div>
            <button
              className="btn primary large full"
              onClick={() => {
                setDone(true);
                notify("Entrega en oficina registrada");
              }}
            >
              <Icon name="check" /> Confirmar entrega
            </button>
          </section>
          <aside className="office-session delivery">
            <Icon name="verified_user" />
            <h3>Validación requerida</h3>
            <p>Verifica que el CI presentado coincida con el destinatario o persona autorizada.</p>
          </aside>
        </div>
      )}
    </div>
  );
}

function ServiceManagement({ notify }: { notify: (s: string) => void }) {
  const [selected, setSelected] = useState("EXP");
  const [approval, setApproval] = useState<"automatic" | "manual">("automatic");
  const services = [
    ["EXP", "Express", "24 h", "Automática", "Activo"],
    ["STD", "Estándar", "72 h", "Automática", "Activo"],
    ["MDI", "Mismo día", "8 h", "Manual", "Activo"],
    ["CAR", "Carga", "120 h", "Manual", "Activo"],
    ["COD", "Contra entrega", "—", "Manual", "Activo"],
  ];
  return (
    <div className="service-admin-layout">
      <section className="panel service-admin-list">
        <div className="internal-filters">
          <div>
            <Icon name="search" size={18} />
            <input placeholder="Buscar servicio" />
          </div>
        </div>
        {services.map((s) => (
          <button
            className={selected === s[0] ? "active" : ""}
            onClick={() => {
              setSelected(s[0]);
              setApproval(s[3] === "Automática" ? "automatic" : "manual");
            }}
            key={s[0]}
          >
            <span>{s[0]}</span>
            <div>
              <b>{s[1]}</b>
              <small>Compromiso {s[2]}</small>
            </div>
            <Status tone={s[3] === "Automática" ? "green" : "amber"}>{s[3]}</Status>
          </button>
        ))}
      </section>
      <section className="panel service-admin-editor">
        <div className="panel-title">
          <div>
            <span className="eyebrow">SERVICIO {selected}</span>
            <h2>{services.find((s) => s[0] === selected)?.[1]}</h2>
            <p>Configura reglas comerciales y de habilitación para clientes.</p>
          </div>
          <button className="btn secondary">Historial</button>
        </div>
        <div className="settings-content">
          <h3>Confirmación del alta de cliente</h3>
          <p className="settings-description">
            Define qué ocurre cuando un cliente solicita habilitar este servicio desde StageCLI.
          </p>
          <div className="approval-rule-options">
            <button
              className={approval === "automatic" ? "active" : ""}
              onClick={() => setApproval("automatic")}
            >
              <span>
                <Icon name="bolt" />
              </span>
              <div>
                <b>Confirmación automática</b>
                <p>El servicio se habilita inmediatamente si la cuenta está verificada.</p>
              </div>
              <Icon
                name={approval === "automatic" ? "radio_button_checked" : "radio_button_unchecked"}
              />
            </button>
            <button
              className={approval === "manual" ? "active" : ""}
              onClick={() => setApproval("manual")}
            >
              <span>
                <Icon name="manage_search" />
              </span>
              <div>
                <b>Confirmación manual</b>
                <p>Un administrador debe revisar y aprobar cada solicitud.</p>
              </div>
              <Icon
                name={approval === "manual" ? "radio_button_checked" : "radio_button_unchecked"}
              />
            </button>
          </div>
          {approval === "manual" && (
            <div className="manual-approval-settings">
              <label className="field">
                <span>Rol responsable</span>
                <select>
                  <option>Administrador comercial</option>
                  <option>Supervisor de operaciones</option>
                </select>
              </label>
              <label className="field">
                <span>Plazo de respuesta</span>
                <select>
                  <option>4 horas hábiles</option>
                  <option>1 día hábil</option>
                </select>
              </label>
              <label className="default-address-check">
                <input type="checkbox" defaultChecked /> Notificar solicitudes nuevas por correo y
                WhatsApp
              </label>
            </div>
          )}
          <h3>Disponibilidad por tipo de cliente</h3>
          <div className="client-type-rules">
            <label>
              <input type="checkbox" defaultChecked /> Persona natural <small>Llave: CI</small>
            </label>
            <label>
              <input type="checkbox" defaultChecked /> Empresa <small>Llave: NIT</small>
            </label>
            <label>
              <input type="checkbox" defaultChecked /> Corporativo{" "}
              <small>NIT y usuarios asociados</small>
            </label>
          </div>
          <div className="settings-footer service-footer">
            <span>Último cambio por María Salinas · hoy 11:18</span>
            <button
              className="btn primary"
              onClick={() => notify("Regla de confirmación guardada")}
            >
              Guardar configuración
            </button>
          </div>
        </div>
      </section>
    </div>
  );
}

function ElectronicInvoicesAdmin({ notify }: { notify: (s: string) => void }) {
  const [selected, setSelected] = useState("1842");
  const invoices = [
    ["1842", "BCP-00012345", "Tienda Kantuta SRL", "1023456027", "Bs 150,00", "Emitida"],
    ["1841", "BCP-00012344", "Marco Quispe", "6543210 LP", "Bs 62,00", "Emitida"],
    ["1840", "Corte NOV-02", "Comercial Andina", "1028445218", "Bs 12.480,00", "Pendiente"],
    ["1839", "BCP-00012338", "Farmacia Vida", "2945187012", "Bs 45,00", "Rechazada"],
  ];
  return (
    <div className="admin-invoice-layout">
      <section className="panel admin-invoice-list">
        <div className="internal-filters">
          <div>
            <Icon name="search" size={18} />
            <input placeholder="Número, guía, NIT o CUF" />
          </div>
          <button>
            <Icon name="filter_list" size={17} />
            Estado
          </button>
        </div>
        {invoices.map((i) => (
          <button
            className={selected === i[0] ? "active" : ""}
            onClick={() => setSelected(i[0])}
            key={i[0]}
          >
            <div>
              <b>Factura N.º {i[0]}</b>
              <Status tone={i[5] === "Emitida" ? "green" : i[5] === "Pendiente" ? "amber" : "red"}>
                {i[5]}
              </Status>
            </div>
            <p>{i[2]}</p>
            <small>
              {i[1]} · NIT/CI {i[3]}
              <strong>{i[4]}</strong>
            </small>
          </button>
        ))}
      </section>
      <section className="panel admin-invoice-viewer">
        <div className="admin-invoice-toolbar">
          <div>
            <span className="eyebrow">CONSULTA DE FACTURA ELECTRÓNICA</span>
            <h2>Factura N.º {selected}</h2>
            <p>ERPbo · CUF validado en línea</p>
          </div>
          <div>
            <button
              className="btn secondary"
              onClick={() => notify("Factura verificada con ERPbo")}
            >
              <Icon name="verified" /> Verificar
            </button>
            <button className="btn secondary">
              <Icon name="print" /> Imprimir
            </button>
            <button className="btn primary" onClick={() => notify("PDF de factura descargado")}>
              <Icon name="picture_as_pdf" /> PDF
            </button>
          </div>
        </div>
        <div className="invoice-paper-wrap">
          <ElectronicInvoiceDocument invoice={selected} />
        </div>
        <div className="invoice-technical-data">
          <p>
            <span>Estado ERPbo</span>
            <Status tone={selected === "1839" ? "red" : "green"}>
              {selected === "1839" ? "Rechazada" : "Emitida"}
            </Status>
          </p>
          <p>
            <span>CUF</span>
            <b className="mono">A8F2D3E7...98A1</b>
          </p>
          <p>
            <span>Código recepción</span>
            <b>ERP-8921842</b>
          </p>
          <p>
            <span>Última consulta</span>
            <b>Hoy · 11:42</b>
          </p>
        </div>
      </section>
    </div>
  );
}

function AdminCatalog({ page, notify }: { page: string; notify: (s: string) => void }) {
  const configs: Record<string, { title: string; headers: string[]; rows: string[][] }> = {
    branches: {
      title: "Sucursales y hubs",
      headers: ["Código", "Nombre", "Tipo", "Ciudad", "Horario hoy", "Estado"],
      rows: [
        ["SCZ", "Santa Cruz Equipetrol", "Oficina", "Santa Cruz", "08:00–19:00", "Activa"],
        ["CBB", "Hub Cochabamba", "Hub", "Cochabamba", "24 horas", "Activa"],
        ["LPZ", "La Paz Central", "Oficina", "La Paz", "08:00–19:00", "Activa"],
        ["EAL", "El Alto", "Oficina", "La Paz", "08:30–18:30", "Activa"],
      ],
    },
    users: {
      title: "Usuarios y roles",
      headers: ["Usuario", "Login", "Roles", "Sucursales", "Último acceso", "Estado"],
      rows: [
        ["Patricia Gutiérrez", "patricia.g", "Supervisora", "SCZ", "Hoy, 10:42", "Activo"],
        ["Diego Arce", "diego.a", "Cajero", "SCZ", "Hoy, 09:15", "Activo"],
        ["Mario Lima", "mario.l", "Almacén", "CBB", "Ayer, 18:30", "Activo"],
        ["Ana Suárez", "ana.s", "Operadora", "LPZ", "18/11, 15:22", "Bloqueado"],
      ],
    },
    staff: {
      title: "Personal y mensajeros",
      headers: ["Nombre", "Tipo", "Sucursal", "Vehículo", "Zonas", "Puntaje"],
      rows: [
        ["Juan Mamani", "Mensajero", "SCZ", "Moto 2345-KLM", "Z07", "4,8"],
        ["Luis Choque", "Mensajero", "SCZ", "Furgón 3456-PQR", "Z03", "4,6"],
        ["Patricia Gutiérrez", "Supervisora", "SCZ", "—", "Todas", "4,9"],
        ["María Vaca", "Mensajera", "LPZ", "Moto 4421-RTY", "Z02, Z04", "4,7"],
      ],
    },
    services: {
      title: "Servicios",
      headers: ["Código", "Nombre", "Ámbito", "Compromiso", "Seguro", "Visible"],
      rows: [
        ["EXP", "Express", "Nacional", "24 h", "Opcional", "Sí"],
        ["STD", "Estándar", "Nacional", "72 h", "Opcional", "Sí"],
        ["MDI", "Mismo día", "Local", "8 h", "Opcional", "Sí"],
        ["CAR", "Carga", "Nacional", "120 h", "Opcional", "Sí"],
      ],
    },
    clients: {
      title: "Clientes",
      headers: [
        "Código",
        "Nombre / razón social",
        "Tipo",
        "Llave",
        "Modalidad",
        "Cuenta corriente",
        "Estado",
      ],
      rows: [
        [
          "CLI-00182",
          "Tienda Kantuta SRL",
          "Corporativo",
          "NIT 1023456027",
          "Crédito 30 días",
          "Bs 620,00",
          "Activo",
        ],
        [
          "CLI-00164",
          "Comercial Andina",
          "Corporativo",
          "NIT 1028445218",
          "Crédito 15 días",
          "Bs 4.280,00",
          "Activo",
        ],
        ["CLI-00141", "Marco Quispe", "Persona", "CI 6543210 LP", "Contado", "No aplica", "Activo"],
        [
          "CLI-00098",
          "Textiles Oriente",
          "Empresa",
          "NIT 1984563014",
          "Crédito 30 días",
          "Bs 8.420,00",
          "Bloqueado",
        ],
      ],
    },
    billing: {
      title: "Facturación ERPbo",
      headers: ["Factura", "Guía / corte", "Cliente", "Monto", "Fecha", "Estado"],
      rows: [
        ["1842", "BCP-00012345", "Tienda Kantuta SRL", "Bs 150,00", "20/11/2026", "Emitida"],
        ["1841", "BCP-00012344", "Marco Quispe", "Bs 62,00", "20/11/2026", "Emitida"],
        ["1840", "Corte NOV-02", "Comercial Andina", "Bs 12.480,00", "20/11/2026", "Pendiente"],
        ["1839", "BCP-00012338", "Farmacia Vida", "Bs 45,00", "19/11/2026", "Rechazada"],
      ],
    },
  };
  const c = configs[page] || configs.clients;
  return (
    <section className="panel admin-catalog">
      <div className="catalog-tabs">
        <button className="active">{c.title}</button>
        {page === "users" && (
          <>
            <button>Roles</button>
            <button>Dispositivos</button>
          </>
        )}
      </div>
      <div className="internal-filters">
        <div>
          <Icon name="search" size={19} />
          <input placeholder={`Buscar en ${c.title.toLowerCase()}`} />
        </div>
        <button>
          <Icon name="filter_list" size={17} /> Filtros
        </button>
        <button>
          <Icon name="download" size={17} /> Exportar
        </button>
      </div>
      <table className="internal-table">
        <thead>
          <tr>
            {c.headers.map((h) => (
              <th key={h}>{h}</th>
            ))}
            <th />
          </tr>
        </thead>
        <tbody>
          {c.rows.map((r) => (
            <tr key={r[0]}>
              {r.map((v, i) => (
                <td key={v}>
                  {i === 0 ? (
                    <b className="mono">{v}</b>
                  ) : i === r.length - 1 && ["Activo", "Activa", "Emitida", "Sí"].includes(v) ? (
                    <Status tone="green">{v}</Status>
                  ) : i === r.length - 1 && ["Bloqueado", "Rechazada"].includes(v) ? (
                    <Status tone="red">{v}</Status>
                  ) : i === r.length - 1 && v === "Pendiente" ? (
                    <Status tone="amber">{v}</Status>
                  ) : (
                    v
                  )}
                </td>
              ))}
              <td>
                <button className="row-menu" onClick={() => notify(`${c.title}: edición abierta`)}>
                  <Icon name="more_vert" />
                </button>
              </td>
            </tr>
          ))}
        </tbody>
      </table>
      <div className="table-pagination">
        <span>Mostrando 1–4 de 24 registros</span>
        <div>
          <button>
            <Icon name="chevron_left" />
          </button>
          <button className="active">1</button>
          <button>2</button>
          <button>3</button>
          <button>
            <Icon name="chevron_right" />
          </button>
        </div>
      </div>
    </section>
  );
}

function CompanySettings({ notify }: { notify: (s: string) => void }) {
  const [tab, setTab] = useState("Datos");
  return (
    <section className="panel company-settings">
      <div className="settings-tabs">
        {["Datos", "Operación", "Integraciones"].map((t) => (
          <button className={tab === t ? "active" : ""} onClick={() => setTab(t)} key={t}>
            {t}
          </button>
        ))}
      </div>
      {tab === "Datos" && (
        <div className="settings-content">
          <div className="company-logo-upload">
            <span>BCP</span>
            <div>
              <h3>Logo de la empresa</h3>
              <p>PNG o SVG · máximo 2 MB</p>
              <button>Cambiar logo</button>
            </div>
          </div>
          <div className="form-grid three">
            <Field label="Nombre comercial" value="BC&Plus Courier Bolivia" />
            <Field label="Razón social" value="BC&Plus Courier Bolivia SRL" />
            <Field label="NIT" value="1023456027" />
            <Field label="Sigla" value="BCP" />
            <Field label="Teléfono principal" value="+591 3 3456789" />
            <Field label="Correo" value="operaciones@bcplus.bo" />
          </div>
          <div className="brand-color">
            <div>
              <h3>Color principal</h3>
              <p>Se aplica en todas las aplicaciones del tenant.</p>
            </div>
            <span />
            <b>#0F4C81</b>
            <button>Vista previa</button>
          </div>
        </div>
      )}
      {tab === "Operación" && (
        <div className="settings-content">
          <div className="form-grid three">
            <Field label="Corte de recojos" value="16:00" />
            <Field label="Corte de cambios" value="07:30" />
            <Field label="Intentos de entrega" value="2" />
            <Field label="Radio permitido POD (m)" value="200" />
            <Field label="Días de custodia" value="5" />
            <Field label="Recojos por mensajero" value="5" />
          </div>
          <div className="settings-note">
            <Icon name="info" />
            <span>
              Estos cambios se aplican a todas las sucursales, excepto donde exista una
              configuración específica.
            </span>
          </div>
        </div>
      )}
      {tab === "Integraciones" && (
        <div className="integration-grid">
          {[
            ["ERPbo", "Facturación electrónica", "check_circle", "Conectado"],
            ["WhatsApp Business", "Notificaciones y autogestión", "check_circle", "Conectado"],
            ["Pagos QR", "Cobros y conciliación", "check_circle", "Conectado"],
            ["Google Maps", "Mapas y optimización", "check_circle", "Conectado"],
          ].map((i) => (
            <article key={i[0]}>
              <span>
                <Icon name={i[2]} />
              </span>
              <div>
                <h3>{i[0]}</h3>
                <p>{i[1]}</p>
                <Status tone="green">{i[3]}</Status>
              </div>
              <button onClick={() => notify(`Conexión con ${i[0]} verificada`)}>
                Probar conexión
              </button>
            </article>
          ))}
        </div>
      )}
      <div className="settings-footer">
        <span>Último cambio por María Salinas · hoy 09:42</span>
        <button className="btn primary" onClick={() => notify("Configuración guardada")}>
          Guardar cambios
        </button>
      </div>
    </section>
  );
}

function RatesEditor() {
  const cities = ["LPZ", "EAL", "CBB", "SCZ", "SRE"];
  return (
    <div className="rates-layout">
      <section className="panel rate-matrix">
        <div className="internal-panel-head">
          <div>
            <h2>Tarifa Nacional Estándar</h2>
            <p>Matriz origen × destino · vigente desde 01/11/2026</p>
          </div>
          <button>Importar Excel</button>
        </div>
        <div className="matrix-wrap">
          <table>
            <thead>
              <tr>
                <th>Origen / destino</th>
                {cities.map((c) => (
                  <th key={c}>{c}</th>
                ))}
              </tr>
            </thead>
            <tbody>
              {cities.map((o, i) => (
                <tr key={o}>
                  <th>{o}</th>
                  {cities.map((d, j) => (
                    <td
                      className={i === j ? "disabled" : i === 0 && j === 3 ? "selected" : ""}
                      key={d}
                    >
                      {i === j ? "—" : `Bs ${45 + Math.abs(i - j) * 8}`}
                    </td>
                  ))}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        <div className="matrix-legend">
          <span>Importe base hasta 1 kg</span>
          <small>Selecciona una celda para editar sus rangos.</small>
        </div>
      </section>
      <aside className="panel rate-editor">
        <span className="eyebrow">EDITANDO RUTA</span>
        <h2>La Paz → Santa Cruz</h2>
        <p>Servicio Estándar · Nacional</p>
        <h3>Rangos de peso</h3>
        {[
          ["0", "1", "45,00"],
          ["1,01", "5", "65,00"],
          ["5,01", "10", "92,00"],
          ["10,01", "20", "145,00"],
        ].map((r, i) => (
          <div className="weight-range" key={i}>
            <input defaultValue={r[0]} />
            <span>hasta</span>
            <input defaultValue={r[1]} />
            <input defaultValue={r[2]} />
            <button>
              <Icon name="delete" size={17} />
            </button>
          </div>
        ))}
        <button className="add-range">
          <Icon name="add" size={17} /> Agregar rango
        </button>
        <div className="rate-simulator">
          <h3>Simulador</h3>
          <p>
            <span>3,5 kg · LPZ → SCZ</span>
            <strong>Bs 65,00</strong>
          </p>
          <small>Base Bs 45 + peso adicional Bs 20</small>
        </div>
        <button className="btn primary full">Guardar tarifa</button>
      </aside>
    </div>
  );
}

function CashControl({ notify }: { notify: (s: string) => void }) {
  return (
    <>
      <div className="internal-kpi-grid four">
        <InternalKpi
          icon="payments"
          label="Efectivo esperado"
          value="Bs 18.420"
          change="18 jornadas"
          tone="blue"
        />
        <InternalKpi
          icon="account_balance"
          label="Entregado en caja"
          value="Bs 12.680"
          change="12 jornadas arqueadas"
          tone="green"
        />
        <InternalKpi
          icon="pending_actions"
          label="Pendiente"
          value="Bs 5.740"
          change="6 mensajeros"
          tone="orange"
        />
        <InternalKpi
          icon="difference"
          label="Diferencias"
          value="− Bs 35"
          change="2 jornadas"
          tone="red"
        />
      </div>
      <section className="panel admin-catalog">
        <div className="catalog-tabs">
          <button className="active">Jornadas de hoy</button>
          <button>Pagos QR</button>
          <button>Historial</button>
        </div>
        <table className="internal-table">
          <thead>
            <tr>
              <th>Mensajero</th>
              <th>Vehículo</th>
              <th>Cobros</th>
              <th>Esperado</th>
              <th>Entregado</th>
              <th>Diferencia</th>
              <th>Estado</th>
              <th />
            </tr>
          </thead>
          <tbody>
            {[
              ["Juan Mamani", "2345-KLM", "5", "Bs 1.485", "Bs 1.485", "Bs 0", "Por arquear"],
              ["Luis Choque", "3456-PQR", "8", "Bs 2.860", "Bs 2.825", "− Bs 35", "Diferencia"],
              ["María Vaca", "4421-RTY", "4", "Bs 980", "Bs 980", "Bs 0", "Arqueado"],
              ["Andrés Ríos", "5681-ASD", "6", "Bs 1.745", "—", "—", "En ruta"],
            ].map((r) => (
              <tr key={r[0]}>
                <td>
                  <b>{r[0]}</b>
                </td>
                {r.slice(1, 6).map((c) => (
                  <td key={c}>{c}</td>
                ))}
                <td>
                  <Status
                    tone={
                      r[6] === "Arqueado"
                        ? "green"
                        : r[6] === "Diferencia"
                          ? "red"
                          : r[6] === "En ruta"
                            ? "blue"
                            : "amber"
                    }
                  >
                    {r[6]}
                  </Status>
                </td>
                <td>
                  <button
                    className="btn secondary small"
                    onClick={() => notify(`Arqueo abierto: ${r[0]}`)}
                  >
                    Arquear
                  </button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </section>
    </>
  );
}

function NotificationTemplates() {
  const [selected, setSelected] = useState(0);
  const templates = [
    ["Envío registrado", "Registro de preguía", "98,4%"],
    ["Día de entrega", "Ruta publicada", "97,8%"],
    ["En camino", "A 2 paradas", "99,1%"],
    ["Entregado", "POD registrado", "99,5%"],
    ["Intento fallido", "No entrega", "96,2%"],
  ];
  return (
    <div className="notification-layout">
      <section className="panel template-list">
        <div className="internal-filters">
          <div>
            <Icon name="search" size={19} />
            <input placeholder="Buscar plantilla" />
          </div>
        </div>
        {templates.map((t, i) => (
          <button
            className={selected === i ? "active" : ""}
            onClick={() => setSelected(i)}
            key={t[0]}
          >
            <span>
              <Icon name="chat" />
            </span>
            <div>
              <b>{t[0]}</b>
              <small>{t[1]}</small>
            </div>
            <Status tone="green">Aprobada</Status>
            <strong>
              {t[2]}
              <small>entrega</small>
            </strong>
          </button>
        ))}
      </section>
      <section className="panel template-editor">
        <span className="eyebrow">PLANTILLA DE WHATSAPP</span>
        <h2>{templates[selected][0]}</h2>
        <label className="panel-field">
          <span>Nombre en Meta</span>
          <input
            value={`scb_${templates[selected][0].toLowerCase().replaceAll(" ", "_")}`}
            readOnly
          />
        </label>
        <label className="panel-field">
          <span>Mensaje</span>
          <textarea
            defaultValue={
              "Hola {{nombre}}, tu envío {{guia}} está en camino. Llegará hoy entre {{ventana}}. Sigue su ubicación aquí: {{enlace}}"
            }
          />
        </label>
        <div className="variables">
          <b>Variables</b>
          {["{{nombre}}", "{{guia}}", "{{ventana}}", "{{enlace}}"].map((v) => (
            <button key={v}>{v}</button>
          ))}
        </div>
        <button className="btn primary">Guardar plantilla</button>
      </section>
      <aside className="whatsapp-preview">
        <div className="wa-head">
          <span>BCP</span>
          <div>
            <b>BC&Plus Courier Bolivia</b>
            <small>Empresa verificada</small>
          </div>
        </div>
        <div className="wa-chat">
          <div className="wa-bubble">
            Hola Ana, tu envío <b>BCP-00012345</b> está en camino. Llegará hoy entre{" "}
            <b>10:00 y 12:00</b>.<small>09:48 ✓✓</small>
            <button>Ver seguimiento</button>
          </div>
        </div>
      </aside>
    </div>
  );
}

function Reports() {
  return (
    <div className="report-grid">
      {[
        ["monitoring", "Envíos por período", "Volumen, estados y servicios"],
        ["delivery_truck_speed", "Productividad por mensajero", "Entregas, recojos y kilómetros"],
        ["schedule", "Entregas a tiempo", "Cumplimiento de SLA por sucursal"],
        ["cancel", "Motivos de no entrega", "Intentos fallidos y tendencias"],
        ["payments", "Ventas por cliente", "Facturación, servicios y márgenes"],
        ["account_balance", "Cobros por medio", "Efectivo, QR, crédito y por cobrar"],
        ["gavel", "Reporte ATT", "Información regulatoria consolidada"],
        ["star", "Calificaciones", "Experiencia del destinatario"],
      ].map((r) => (
        <article className="panel" key={r[1]}>
          <span>
            <Icon name={r[0]} size={27} />
          </span>
          <h3>{r[1]}</h3>
          <p>{r[2]}</p>
          <div>
            <button>
              Ver reporte <Icon name="arrow_forward" size={17} />
            </button>
            <button>
              <Icon name="more_vert" />
            </button>
          </div>
        </article>
      ))}
    </div>
  );
}

function BackofficeContent({ page, notify }: { page: string; notify: (s: string) => void }) {
  if (page === "companies") return <Companies notify={notify} />;
  if (page === "company-detail") return <TenantDetail notify={notify} />;
  if (page === "monitoring") return <PlatformMonitoring />;
  return <GlobalCatalogs />;
}

function Companies({ notify }: { notify: (s: string) => void }) {
  return (
    <>
      <div className="internal-kpi-grid four">
        <InternalKpi
          icon="domain"
          label="Empresas activas"
          value="24"
          change="+3 este trimestre"
          tone="blue"
        />
        <InternalKpi
          icon="package_2"
          label="Guías este mes"
          value="184K"
          change="+18% mensual"
          tone="green"
        />
        <InternalKpi
          icon="group"
          label="Usuarios"
          value="1.286"
          change="92% activos"
          tone="purple"
        />
        <InternalKpi
          icon="cloud_done"
          label="Disponibilidad"
          value="99,98%"
          change="Todos los servicios OK"
          tone="green"
        />
      </div>
      <section className="panel admin-catalog">
        <div className="internal-filters">
          <div>
            <Icon name="search" size={19} />
            <input placeholder="Buscar empresa por nombre o sigla" />
          </div>
          <button>
            Estado <Icon name="expand_more" size={17} />
          </button>
          <button>
            Tipo <Icon name="expand_more" size={17} />
          </button>
          <button>
            <Icon name="download" size={17} /> Exportar
          </button>
        </div>
        <table className="internal-table companies-table">
          <thead>
            <tr>
              <th>Empresa</th>
              <th>Tipo</th>
              <th>Sucursales</th>
              <th>Usuarios</th>
              <th>Guías del mes</th>
              <th>Estado</th>
              <th>Alta</th>
              <th />
            </tr>
          </thead>
          <tbody>
            {[
              [
                "BCP",
                "BC&Plus Courier Bolivia",
                "Courrier",
                "7",
                "128",
                "28.420",
                "Activa",
                "12/03/2024",
              ],
              ["CBA", "Carga Bolivia Air", "Mixto", "12", "246", "42.180", "Activa", "08/08/2023"],
              ["RDX", "Rápido Express", "Courrier", "4", "68", "12.840", "Activa", "21/01/2025"],
              [
                "AAS",
                "AeroAndes",
                "Aerolínea",
                "9",
                "154",
                "18.620",
                "En implementación",
                "14/11/2026",
              ],
              [
                "MNS",
                "Mensajería Nacional",
                "Courrier",
                "3",
                "42",
                "6.280",
                "Suspendida",
                "02/06/2024",
              ],
            ].map((r, i) => (
              <tr key={r[0]}>
                <td>
                  <div className={`company-cell co${i}`}>
                    <span>{r[0]}</span>
                    <div>
                      <b>{r[1]}</b>
                      <small>{r[0].toLowerCase()}.stagecargo.app</small>
                    </div>
                  </div>
                </td>
                {r.slice(2, 6).map((c, j) => (
                  <td key={c}>{j === 3 ? <b>{c}</b> : c}</td>
                ))}
                <td>
                  <Status
                    tone={r[6] === "Activa" ? "green" : r[6] === "Suspendida" ? "red" : "amber"}
                  >
                    {r[6]}
                  </Status>
                </td>
                <td>{r[7]}</td>
                <td>
                  <button className="row-menu" onClick={() => notify(`Ficha de ${r[1]} abierta`)}>
                    <Icon name="more_vert" />
                  </button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </section>
    </>
  );
}

function TenantDetail({ notify }: { notify: (s: string) => void }) {
  return (
    <div className="tenant-detail-grid">
      <section className="panel tenant-profile">
        <div className="tenant-profile-head">
          <span>BCP</span>
          <div>
            <h2>BC&Plus Courier Bolivia</h2>
            <p>Courrier nacional · Tenant activo</p>
            <Status tone="green">Activa</Status>
          </div>
          <button>
            <Icon name="edit" /> Editar
          </button>
        </div>
        <div className="tenant-data">
          <p>
            <span>Sigla</span>
            <b>BCP</b>
          </p>
          <p>
            <span>NIT</span>
            <b>1023456027</b>
          </p>
          <p>
            <span>Fecha de alta</span>
            <b>12/03/2024</b>
          </p>
          <p>
            <span>Administrador</span>
            <b>María Salinas</b>
          </p>
          <p>
            <span>Celular</span>
            <b>+591 71234567</b>
          </p>
          <p>
            <span>Correo</span>
            <b>admin@bcplus.bo</b>
          </p>
        </div>
      </section>
      <aside className="support-mode">
        <Icon name="visibility" />
        <div>
          <b>Modo soporte</b>
          <p>
            Ingresa al tenant en modo de solo lectura. La sesión quedará registrada en auditoría.
          </p>
          <button onClick={() => notify("Modo soporte iniciado en solo lectura")}>
            Entrar como soporte
          </button>
        </div>
      </aside>
      <section className="panel tenant-limits">
        <div className="internal-panel-head">
          <div>
            <h2>Uso y límites</h2>
            <p>Consumo del plan Enterprise</p>
          </div>
          <button>Editar límites</button>
        </div>
        {[
          ["Usuarios", "128 de 250", "51%"],
          ["Sucursales", "7 de 20", "35%"],
          ["Almacenamiento", "42 GB de 100 GB", "42%"],
          ["Guías mensuales", "28.420 de 100.000", "28%"],
        ].map((l) => (
          <div key={l[0]}>
            <p>
              <b>{l[0]}</b>
              <span>{l[1]}</span>
            </p>
            <i>
              <em style={{ width: l[2] }} />
            </i>
          </div>
        ))}
      </section>
      <section className="panel tenant-integrations">
        <div className="internal-panel-head">
          <div>
            <h2>Integraciones habilitadas</h2>
            <p>Estado de conexión</p>
          </div>
        </div>
        {[
          ["ERPbo", "Facturación", "Operativa"],
          ["WhatsApp", "Mensajería", "Operativa"],
          ["QR Simple", "Pagos", "Operativa"],
          ["Google Maps", "Geolocalización", "Operativa"],
        ].map((i) => (
          <div key={i[0]}>
            <span>
              <Icon name="extension" />
            </span>
            <div>
              <b>{i[0]}</b>
              <small>{i[1]}</small>
            </div>
            <Status tone="green">{i[2]}</Status>
          </div>
        ))}
      </section>
    </div>
  );
}

function PlatformMonitoring() {
  return (
    <>
      <div className="platform-health">
        <div>
          <span>
            <i />
          </span>
          <div>
            <h2>Todos los sistemas operativos</h2>
            <p>Última comprobación hace 32 segundos</p>
          </div>
          <strong>
            99,98%<small>últimos 30 días</small>
          </strong>
        </div>
        <button>Ver historial de incidentes</button>
      </div>
      <div className="internal-kpi-grid four">
        <InternalKpi
          icon="speed"
          label="API · p95"
          value="182 ms"
          change="Dentro del objetivo"
          tone="green"
        />
        <InternalKpi
          icon="sync"
          label="Colas pendientes"
          value="248"
          change="Procesando normalmente"
          tone="blue"
        />
        <InternalKpi
          icon="error"
          label="Errores última hora"
          value="12"
          change="0,02% de solicitudes"
          tone="orange"
        />
        <InternalKpi
          icon="cloud"
          label="Almacenamiento"
          value="1,8 TB"
          change="62% de capacidad"
          tone="purple"
        />
      </div>
      <div className="monitoring-grid">
        <section className="panel service-health">
          <div className="internal-panel-head">
            <div>
              <h2>Servicios de plataforma</h2>
              <p>Estado en tiempo real</p>
            </div>
          </div>
          {[
            ["API principal", "Operativo", "99,99%", "142 ms"],
            ["Base de datos", "Operativo", "100%", "18 ms"],
            ["Cola de notificaciones", "Operativo", "99,97%", "248 pendientes"],
            ["Facturación ERPbo", "Degradado", "98,82%", "32 pendientes"],
            ["Almacenamiento de evidencias", "Operativo", "99,99%", "1,8 TB"],
          ].map((s) => (
            <div key={s[0]}>
              <i className={s[1] === "Degradado" ? "warning" : ""} />
              <b>{s[0]}</b>
              <Status tone={s[1] === "Degradado" ? "amber" : "green"}>{s[1]}</Status>
              <span>{s[2]}</span>
              <small>{s[3]}</small>
            </div>
          ))}
        </section>
        <section className="panel tenant-health">
          <div className="internal-panel-head">
            <div>
              <h2>Atención requerida</h2>
              <p>Por empresa</p>
            </div>
          </div>
          {[
            ["AAS", "AeroAndes", "12 dispositivos sin sincronizar", "Hace 3 h"],
            ["CBA", "Carga Bolivia Air", "18 facturas en cola", "Hace 42 min"],
            ["MNS", "Mensajería Nacional", "Almacenamiento al 92%", "Hace 1 día"],
          ].map((t) => (
            <div key={t[0]}>
              <span>{t[0]}</span>
              <div>
                <b>{t[1]}</b>
                <p>{t[2]}</p>
              </div>
              <time>{t[3]}</time>
              <Icon name="chevron_right" />
            </div>
          ))}
        </section>
      </div>
    </>
  );
}

function GlobalCatalogs() {
  const [tab, setTab] = useState("Ciudades");
  return (
    <section className="panel global-catalogs">
      <div className="settings-tabs">
        {[
          "Ciudades",
          "Estados de tracking",
          "Motivos de no entrega",
          "Plantillas base",
          "Tipos de carga",
        ].map((t) => (
          <button className={tab === t ? "active" : ""} onClick={() => setTab(t)} key={t}>
            {t}
          </button>
        ))}
      </div>
      <div className="internal-filters">
        <div>
          <Icon name="search" size={19} />
          <input placeholder={`Buscar en ${tab.toLowerCase()}`} />
        </div>
        <button>
          <Icon name="add" size={17} /> Nuevo
        </button>
      </div>
      <table className="internal-table">
        <thead>
          <tr>
            <th>Código</th>
            <th>Nombre</th>
            <th>Grupo / departamento</th>
            <th>Uso global</th>
            <th>Estado</th>
            <th />
          </tr>
        </thead>
        <tbody>
          {(tab === "Ciudades"
            ? [
                ["LPZ", "La Paz", "La Paz", "24 empresas"],
                ["SCZ", "Santa Cruz", "Santa Cruz", "24 empresas"],
                ["CBB", "Cochabamba", "Cochabamba", "22 empresas"],
                ["SRE", "Sucre", "Chuquisaca", "18 empresas"],
              ]
            : [
                ["REC", "Recogido", "Operación", "24 empresas"],
                ["RUT", "En camino", "Distribución", "24 empresas"],
                ["ENT", "Entregado", "Final", "24 empresas"],
                ["DEV", "Devolución", "Excepción", "21 empresas"],
              ]
          ).map((r) => (
            <tr key={r[0]}>
              <td>
                <b className="mono">{r[0]}</b>
              </td>
              {r.slice(1).map((c) => (
                <td key={c}>{c}</td>
              ))}
              <td>
                <Status tone="green">Activo</Status>
              </td>
              <td>
                <button className="row-menu">
                  <Icon name="more_vert" />
                </button>
              </td>
            </tr>
          ))}
        </tbody>
      </table>
    </section>
  );
}

function MessengerApp({
  page,
  setPage,
  notify,
}: {
  page: MsgPage;
  setPage: (p: MsgPage) => void;
  notify: (s: string) => void;
}) {
  const [userMenu, setUserMenu] = useState(false);
  const titles: Record<MsgPage, string> = {
    tablero: "Mi jornada",
    ruta: "Ruta de hoy",
    scanner: "Escanear piezas",
    parada: "Parada 8 de 18",
    entrega: "Confirmar entrega",
    cobro: "Registrar cobro",
    carga: "Recepción de correspondencia",
    oficina: "Correspondencia en oficina",
    "guia-manual": "Registrar guía manual",
    chatcentral: "Chat con central",
    etiquetas: "Imprimir stickers",
    recojos: "Bolsa de recojos",
    observar: "Observar envío",
    mostrador: "Mostrador móvil",
    "despacho-dia": "Despacho del día",
    "sin-impresora": "Contingencia de impresión",
    cierre: "Cerrar jornada",
  };
  const tabs: { id: MsgPage; icon: string; label: string }[] = [
    { id: "tablero", icon: "space_dashboard", label: "Tablero" },
    { id: "ruta", icon: "map", label: "Ruta" },
    { id: "scanner", icon: "qr_code_scanner", label: "Escanear" },
    { id: "chatcentral", icon: "forum", label: "Central" },
    { id: "cierre", icon: "more_horiz", label: "Más" },
  ];
  return (
    <div className="messenger-stage">
      <div className="phone-app">
        <header className="msg-header">
          <div>
            <button className="msg-logo" onClick={() => setPage("tablero")}>
              <Icon name="local_shipping" />
            </button>
            <div>
              <small>STAGE MESSENGER</small>
              <h1>{titles[page]}</h1>
            </div>
          </div>
          <div className="sync">
            <i />
            <span>Sincronizado</span>
          </div>
          <button onClick={() => setUserMenu(!userMenu)} aria-label="Menú de Juan Mamani">
            <Icon name="account_circle" />
          </button>
          {userMenu && (
            <div className="msg-user-menu">
              <b>Juan Mamani</b>
              <small>Mensajero · BC&Plus</small>
              <button onClick={() => notify("Cuenta de Juan Mamani")}>
                <Icon name="person" /> Mi cuenta
              </button>
              <button onClick={() => notify("Todo está sincronizado. Puedes cerrar sesión.")}>
                <Icon name="devices" /> Sesiones activas
              </button>
              <button onClick={() => notify("Confirma el cierre de sesión después de sincronizar")}>
                <Icon name="logout" /> Cerrar sesión
              </button>
            </div>
          )}
        </header>
        <main className="msg-content">
          {page === "tablero" && <MsgDashboard go={setPage} />}
          {page === "ruta" && <MsgRoute go={setPage} />}
          {page === "scanner" && <Scanner go={setPage} />}
          {page === "parada" && <StopDetail go={setPage} />}
          {page === "entrega" && <Delivery go={setPage} />}
          {page === "cobro" && <Collection go={setPage} notify={notify} />}
          {page === "carga" && <VehicleLoading go={setPage} notify={notify} />}
          {page === "oficina" && <OfficeCorrespondence go={setPage} notify={notify} />}
          {page === "guia-manual" && <ManualGuide go={setPage} notify={notify} />}
          {page === "chatcentral" && <CentralChat notify={notify} />}
          {page === "etiquetas" && <MessengerLabels notify={notify} go={setPage} />}
          {page === "recojos" && <PickupBag go={setPage} notify={notify} />}
          {page === "observar" && <ObserveShipment go={setPage} notify={notify} />}
          {page === "mostrador" && <MobileCounter go={setPage} notify={notify} />}
          {page === "despacho-dia" && <MobileDispatch go={setPage} notify={notify} />}
          {page === "sin-impresora" && <NoPrinter go={setPage} notify={notify} />}
          {page === "cierre" && <DayClose notify={notify} />}
        </main>
        {page !== "chatcentral" && (
          <button className="msg-chat-fab" onClick={() => setPage("chatcentral")} aria-label="Chat">
            <Icon name="forum" />
            <i>2</i>
          </button>
        )}
        <nav className="msg-bottom">
          {tabs.map((t) => (
            <button
              key={t.id}
              className={page === t.id ? "active" : ""}
              onClick={() => setPage(t.id)}
            >
              <Icon name={t.icon} />
              <span>{t.label}</span>
              {t.id === "chatcentral" && <i>2</i>}
            </button>
          ))}
        </nav>
      </div>
      <aside className="prototype-info">
        <span className="eyebrow">STAGEMESSENGER</span>
        <h2>Operación en movimiento</h2>
        <p>Diseñada para usarse con una mano, bajo el sol y aún sin conexión.</p>
        <div>
          <span>
            <Icon name="offline_bolt" />
          </span>
          <b>
            Funciona offline<small>Los eventos se sincronizan al recuperar señal.</small>
          </b>
        </div>
        <div>
          <span>
            <Icon name="touch_app" />
          </span>
          <b>
            Acciones claras<small>Botones grandes y una decisión por pantalla.</small>
          </b>
        </div>
        <div>
          <span>
            <Icon name="location_on" />
          </span>
          <b>
            GPS activo<small>Seguimiento durante toda la jornada.</small>
          </b>
        </div>
      </aside>
    </div>
  );
}

function MsgDashboard({ go }: { go: (p: MsgPage) => void }) {
  const [tab, setTab] = useState("Entregas");
  return (
    <>
      <div className="driver-hello">
        <div>
          <span className="driver-avatar">JM</span>
          <p>
            <small>Jueves, 21 de noviembre</small>
            <b>Hola, Juan</b>
          </p>
        </div>
        <span>
          <Icon name="two_wheeler" /> 2345-KLM
        </span>
      </div>
      <section className="day-progress">
        <div>
          <b>Progreso del día</b>
          <strong>7 de 23</strong>
        </div>
        <div className="progress">
          <i style={{ width: "32%" }} />
        </div>
        <div className="msg-stats">
          <span>
            <b>18</b>
            <small>Entregas</small>
          </span>
          <span>
            <b>5</b>
            <small>Recojos</small>
          </span>
          <span>
            <b>7</b>
            <small>Completadas</small>
          </span>
          <span className="danger">
            <b>1</b>
            <small>Fallida</small>
          </span>
        </div>
      </section>
      <div className="warning-card">
        <Icon name="event_repeat" />
        <div>
          <b>Cambio en tu ruta</b>
          <p>El destinatario reprogramó BCP-00012377. Retírala de tu carga.</p>
        </div>
        <button>
          <Icon name="close" />
        </button>
      </div>
      <div className="msg-operation-shortcuts">
        <button onClick={() => go("carga")}>
          <span>
            <Icon name="local_shipping" />
          </span>
          <div>
            <b>Cargar vehículo</b>
            <small>12 de 15 piezas</small>
          </div>
          <Icon name="chevron_right" />
        </button>
        <button onClick={() => go("recojos")}>
          <span>
            <Icon name="package_2" />
          </span>
          <div>
            <b>Bolsa de recojos</b>
            <small>3 disponibles</small>
          </div>
          <Icon name="chevron_right" />
        </button>
        <button onClick={() => go("chatcentral")}>
          <span>
            <Icon name="forum" />
          </span>
          <div>
            <b>Chat con central</b>
            <small>2 mensajes nuevos</small>
          </div>
          <i>2</i>
        </button>
        <button onClick={() => go("etiquetas")}>
          <span>
            <Icon name="print" />
          </span>
          <div>
            <b>Imprimir stickers</b>
            <small>Impresora conectada</small>
          </div>
          <Icon name="chevron_right" />
        </button>
        <button className="office-transfer-shortcut" onClick={() => go("oficina")}>
          <span>
            <Icon name="move_to_inbox" />
          </span>
          <div>
            <b>Correspondencia en oficina</b>
            <small>Recibir o entregar minidespacho</small>
          </div>
          <Icon name="chevron_right" />
        </button>
        <button className="manual-guide-shortcut" onClick={() => go("guia-manual")}>
          <span>
            <Icon name="post_add" />
          </span>
          <div>
            <b>Registrar guía manual</b>
            <small>Cliente sin cuenta o sin internet</small>
          </div>
          <Icon name="chevron_right" />
        </button>
        <button onClick={() => go("mostrador")}>
          <span>
            <Icon name="storefront" />
          </span>
          <div>
            <b>Modo mostrador móvil</b>
            <small>Nueva guía, despacho y caja</small>
          </div>
          <Icon name="chevron_right" />
        </button>
        <button onClick={() => go("observar")}>
          <span>
            <Icon name="report_problem" />
          </span>
          <div>
            <b>Observar una pieza</b>
            <small>Clasificación, peso o embalaje</small>
          </div>
          <Icon name="chevron_right" />
        </button>
      </div>
      <div className="msg-tabs">
        <button className={tab === "Entregas" ? "active" : ""} onClick={() => setTab("Entregas")}>
          Entregas <span>18</span>
        </button>
        <button className={tab === "Recojos" ? "active" : ""} onClick={() => setTab("Recojos")}>
          Recojos <span>5</span>
        </button>
      </div>
      <div className="next-label">
        <b>Siguiente parada</b>
        <span>Actualizado 09:48</span>
      </div>
      <button className="task-card priority" onClick={() => go("parada")}>
        <span className="order-num">8</span>
        <div className="task-main">
          <div>
            <b>Ana Flores</b>
            <Status tone="orange">En ventana</Status>
          </div>
          <p>
            <Icon name="location_on" size={19} /> Calle Los Pinos 245, Equipetrol
          </p>
          <small>
            <Icon name="schedule" size={18} /> 10:00–12:00 · ETA 10:24
          </small>
          <div className="task-tags">
            <span>2 PIEZAS</span>
            <span>VALIOSO</span>
            <span>COD Bs 1.200</span>
          </div>
        </div>
        <Icon name="chevron_right" />
      </button>
      <div className="next-label">
        <b>Después</b>
        <span>2 paradas cercanas</span>
      </div>
      {[
        ["9", "Edificio Altavista", "Av. San Martín 180", "10:35"],
        ["10", "Marco Salvatierra", "Calle 8 Oeste 42", "10:52"],
      ].map((t) => (
        <button className="task-card compact" key={t[0]} onClick={() => go("parada")}>
          <span className="order-num">{t[0]}</span>
          <div className="task-main">
            <b>{t[1]}</b>
            <p>{t[2]}</p>
            <small>ETA {t[3]}</small>
          </div>
          <Icon name="chevron_right" />
        </button>
      ))}
      <button className="msg-primary" onClick={() => go("ruta")}>
        <Icon name="map" /> Ver ruta en mapa
      </button>
    </>
  );
}

function MsgRoute({ go }: { go: (p: MsgPage) => void }) {
  return (
    <div className="route-screen">
      <div className="mobile-map">
        <div className="map-roads" />
        <div className="route-line" />
        {[7, 8, 9, 10].map((n, i) => (
          <span className={`map-stop ms${i}`} key={n}>
            {n}
          </span>
        ))}
        <span className="courier-pin">
          <Icon name="two_wheeler" />
        </span>
        <button>
          <Icon name="my_location" />
        </button>
      </div>
      <div className="route-sheet">
        <div className="drag" />
        <div className="route-overview">
          <div>
            <small>Ruta Equipetrol · Z07</small>
            <h2>11 paradas pendientes</h2>
          </div>
          <span>
            <b>18,4 km</b>
            <small>Finaliza 14:20</small>
          </span>
        </div>
        <button className="next-stop" onClick={() => go("parada")}>
          <span className="order-num">8</span>
          <div>
            <small>SIGUIENTE · ETA 10:24</small>
            <b>Ana Flores</b>
            <p>Calle Los Pinos 245</p>
          </div>
          <Icon name="chevron_right" />
        </button>
        <button className="msg-primary" onClick={() => go("parada")}>
          <Icon name="navigation" /> Navegar a la parada
        </button>
        <button className="recalc">
          <Icon name="refresh" /> Recalcular ruta
        </button>
      </div>
    </div>
  );
}

function VehicleLoading({ go, notify }: { go: (p: MsgPage) => void; notify: (s: string) => void }) {
  const [loaded, setLoaded] = useState(12);
  const complete = loaded === 15;
  return (
    <>
      <div className="vehicle-load-hero">
        <div>
          <span>
            <Icon name="two_wheeler" />
          </span>
          <div>
            <small>VEHÍCULO ASIGNADO</small>
            <b>Moto · 2345-KLM</b>
            <p>Capacidad 35 kg · 0,18 m³</p>
          </div>
        </div>
        <Status tone={complete ? "green" : "amber"}>
          {complete ? "Carga completa" : "3 pendientes"}
        </Status>
      </div>
      <section className="msg-section load-progress-card">
        <div>
          <span>Piezas cargadas</span>
          <strong>{loaded} de 15</strong>
        </div>
        <i>
          <em style={{ width: `${(loaded / 15) * 100}%` }} />
        </i>
        <p>
          <span>
            <b>28,5 kg</b> de 35 kg
          </span>
          <span>
            <b>0,12 m³</b> de 0,18 m³
          </span>
        </p>
      </section>
      <section className="msg-section">
        <div className="section-line">
          <h3>Pendientes por cargar</h3>
          <b>{15 - loaded} piezas</b>
        </div>
        {[
          ["Parada 8", "Ana Flores", "BCP-00012345-1/2"],
          ["Parada 8", "Ana Flores", "BCP-00012345-2/2"],
          ["Parada 11", "Farmacia Vida", "BCP-00012368-1/1"],
        ]
          .slice(0, 15 - loaded)
          .map((p, i) => (
            <div className="load-piece-row" key={p[2]}>
              <span>{i + 1}</span>
              <div>
                <b>
                  {p[0]} · {p[1]}
                </b>
                <small className="mono">{p[2]}</small>
              </div>
              <Icon name="radio_button_unchecked" />
            </div>
          ))}
      </section>
      <section className="msg-section vehicle-scan-action">
        <span>
          <Icon name={complete ? "check_circle" : "qr_code_scanner"} size={34} />
        </span>
        <div>
          <b>{complete ? "Todas las piezas están cargadas" : "Escanear pieza al vehículo"}</b>
          <p>
            {complete
              ? "La carga coincide con tu ruta publicada."
              : "Lee la etiqueta antes de guardar cada pieza."}
          </p>
        </div>
        <button
          disabled={complete}
          onClick={() => {
            setLoaded(Math.min(15, loaded + 1));
            if (loaded === 14) notify("Carga del vehículo completada");
          }}
        >
          Escanear
        </button>
      </section>
      <div className="sticky-msg-actions single">
        <button className="msg-primary" disabled={!complete} onClick={() => go("ruta")}>
          <Icon name="route" /> Salir a ruta
        </button>
      </div>
    </>
  );
}

function ManualGuide({ go, notify }: { go: (p: MsgPage) => void; notify: (s: string) => void }) {
  const [step, setStep] = useState(1);
  const [shipmentType, setShipmentType] = useState<"Sobre" | "Caja aérea" | "Caja terrestre">(
    "Caja aérea",
  );
  const [category, setCategory] = useState("Electrónicos");
  const [payment, setPayment] = useState<"Efectivo" | "QR" | "Cupón" | "Por cobrar">("Efectivo");
  const [signed, setSigned] = useState(false);
  const [offline, setOffline] = useState(false);
  const total =
    shipmentType === "Sobre" ? "38,00" : shipmentType === "Caja aérea" ? "75,00" : "62,00";

  const next = () => setStep(Math.min(6, step + 1));
  const back = () => setStep(Math.max(1, step - 1));

  if (step === 6)
    return (
      <div className="manual-guide-success">
        <span>
          <Icon name="check_circle" size={58} />
        </span>
        <small>GUÍA REGISTRADA</small>
        <h2 className="mono">BCP-00012548</h2>
        <p>
          El envío quedó registrado como <b>{shipmentType}</b> y el pago fue confirmado por{" "}
          <b>{payment}</b>.
        </p>
        <div className="manual-guide-result-card">
          <span>
            <Icon
              name={
                shipmentType === "Sobre"
                  ? "mail"
                  : shipmentType === "Caja aérea"
                    ? "flight"
                    : "local_shipping"
              }
            />
          </span>
          <div>
            <b>SCZ → LPZ · Estándar</b>
            <small>Entrega estimada: lunes 25/11</small>
          </div>
          <Status tone={offline ? "amber" : "green"}>
            {offline ? "Por sincronizar" : "Sincronizada"}
          </Status>
        </div>
        <div className="manual-guide-result-actions">
          <button
            onClick={() => {
              notify("Sticker enviado a la impresora Zebra");
              go("etiquetas");
            }}
          >
            <Icon name="print" />
            <span>
              <b>Imprimir sticker</b>
              <small>10 × 15 cm · Zebra ZQ320</small>
            </span>
            <Icon name="chevron_right" />
          </button>
          <button onClick={() => notify("Guía enviada por WhatsApp al remitente y destinatario")}>
            <Icon name="chat" />
            <span>
              <b>Enviar por WhatsApp</b>
              <small>Remitente y destinatario</small>
            </span>
            <Icon name="chevron_right" />
          </button>
          <button onClick={() => notify("Guía media carta generada en PDF")}>
            <Icon name="picture_as_pdf" />
            <span>
              <b>Guía electrónica</b>
              <small>Descargar PDF media carta</small>
            </span>
            <Icon name="chevron_right" />
          </button>
        </div>
        <button className="msg-primary" onClick={() => go("tablero")}>
          Volver al tablero
        </button>
        <button
          className="manual-guide-another"
          onClick={() => {
            setSigned(false);
            setStep(1);
          }}
        >
          Registrar otra guía
        </button>
      </div>
    );

  return (
    <>
      <div className="manual-guide-context">
        <div>
          <span>
            <Icon name="post_add" />
          </span>
          <div>
            <small>GUÍA ASISTIDA</small>
            <b>Registro manual en el celular</b>
            <p>Para clientes sin StageCLI o solicitudes en la calle.</p>
          </div>
        </div>
        <label>
          <input
            type="checkbox"
            checked={offline}
            onChange={(event) => setOffline(event.target.checked)}
          />
          <Icon name={offline ? "cloud_off" : "cloud_done"} />
          {offline ? "Sin conexión" : "En línea"}
        </label>
      </div>

      <div className="manual-guide-stepper">
        {[
          ["1", "Remitente"],
          ["2", "Destino"],
          ["3", "Envío"],
          ["4", "Conformidad"],
          ["5", "Cobro"],
        ].map((item, index) => (
          <div
            className={step === index + 1 ? "active" : step > index + 1 ? "done" : ""}
            key={item[0]}
          >
            <span>{step > index + 1 ? <Icon name="check" size={13} /> : item[0]}</span>
            <small>{item[1]}</small>
          </div>
        ))}
      </div>

      {offline && (
        <div className="manual-offline-banner">
          <Icon name="cloud_off" />
          <span>
            <b>Trabajando sin conexión</b>
            <small>
              La guía usará el rango reservado del dispositivo y se enviará al recuperar señal.
            </small>
          </span>
        </div>
      )}

      {step === 1 && (
        <section className="msg-section manual-guide-form">
          <div className="manual-form-heading">
            <span>1</span>
            <div>
              <h2>¿Quién envía?</h2>
              <p>Busca por carnet o registra al cliente en el momento.</p>
            </div>
          </div>
          <label className="msg-input manual-search-client">
            <span>Carnet o NIT *</span>
            <input defaultValue="6543210 LP" />
            <Icon name="search" />
          </label>
          <div className="manual-client-match">
            <span>MQ</span>
            <div>
              <small>CLIENTE ENCONTRADO</small>
              <b>Marco Quispe</b>
              <p>CI 6543210 LP · +591 71234567</p>
            </div>
            <Icon name="verified" />
          </div>
          <div className="manual-contact-choice">
            <span>Enviar la guía al remitente por</span>
            <label>
              <input type="radio" name="guide-channel" defaultChecked /> WhatsApp
            </label>
            <label>
              <input type="radio" name="guide-channel" /> SMS
            </label>
          </div>
          <label className="msg-input">
            <span>Dirección de recojo</span>
            <input defaultValue="Av. 6 de Agosto 2100, Sopocachi" />
            <Icon name="location_on" />
          </label>
        </section>
      )}

      {step === 2 && (
        <section className="msg-section manual-guide-form">
          <div className="manual-form-heading">
            <span>2</span>
            <div>
              <h2>¿Quién recibe?</h2>
              <p>El celular recibirá el enlace de seguimiento.</p>
            </div>
          </div>
          <label className="msg-input">
            <span>Nombre completo *</span>
            <input defaultValue="Ana Flores" />
            <Icon name="person" />
          </label>
          <label className="msg-input">
            <span>Celular *</span>
            <input defaultValue="+591 76543298" />
            <Icon name="phone" />
          </label>
          <div className="manual-frequent-cities">
            <span>Ciudad destino *</span>
            <div>
              {["La Paz", "Cochabamba", "Santa Cruz", "Sucre"].map((city) => (
                <button className={city === "La Paz" ? "active" : ""} key={city}>
                  {city}
                </button>
              ))}
            </div>
          </div>
          <label className="msg-input">
            <span>Dirección *</span>
            <input defaultValue="Calle Los Pinos 245, Equipetrol" />
            <Icon name="location_on" />
          </label>
          <label className="manual-branch-delivery">
            <input type="checkbox" /> La destinataria retirará en una sucursal
          </label>
          <label className="delivery-observations">
            <span>Referencia</span>
            <textarea rows={2} defaultValue="Edificio Torre Sol, puerta de vidrio" />
          </label>
        </section>
      )}

      {step === 3 && (
        <>
          <section className="msg-section manual-guide-form">
            <div className="manual-form-heading">
              <span>3</span>
              <div>
                <h2>¿Qué estás enviando?</h2>
                <p>Clasifica correctamente para definir el modo de transporte.</p>
              </div>
            </div>
            <div className="manual-shipment-types">
              {[
                ["Sobre", "mail", "Solo peso"],
                ["Caja aérea", "flight", "Entrega más rápida"],
                ["Caja terrestre", "local_shipping", "Baterías y restringidos"],
              ].map((item) => (
                <button
                  className={shipmentType === item[0] ? "active" : ""}
                  onClick={() => setShipmentType(item[0] as typeof shipmentType)}
                  key={item[0]}
                >
                  <Icon name={item[1]} />
                  <b>{item[0]}</b>
                  <small>{item[2]}</small>
                  <Icon
                    name={
                      shipmentType === item[0] ? "radio_button_checked" : "radio_button_unchecked"
                    }
                  />
                </button>
              ))}
            </div>
            <div className="manual-category-field">
              <span>Categoría</span>
              <div>
                {["Normal", "Electrónicos", "Frágil", "Refrigerado"].map((item) => (
                  <button
                    className={category === item ? "active" : ""}
                    onClick={() => setCategory(item)}
                    key={item}
                  >
                    {item}
                  </button>
                ))}
              </div>
            </div>
          </section>
          <section className="msg-section manual-piece-card">
            <div className="section-line">
              <h3>Pieza 1 de 1</h3>
              <button>
                <Icon name="add" /> Agregar pieza
              </button>
            </div>
            <label className="msg-input">
              <span>Peso real (kg) *</span>
              <input defaultValue={shipmentType === "Sobre" ? "0,3" : "3,5"} inputMode="decimal" />
              <Icon name="scale" />
            </label>
            {shipmentType !== "Sobre" && (
              <div className="manual-dimensions">
                <Field label="Largo cm" value="30" />
                <b>×</b>
                <Field label="Ancho cm" value="25" />
                <b>×</b>
                <Field label="Alto cm" value="20" />
              </div>
            )}
            <div className="manual-tariff-weight">
              <span>Peso tarifable calculado</span>
              <b>{shipmentType === "Sobre" ? "0,3 kg" : "3,5 kg"}</b>
            </div>
            {shipmentType === "Caja aérea" && category === "Electrónicos" && (
              <div className="manual-battery-warning">
                <Icon name="battery_alert" />
                <span>
                  <b>¿El equipo contiene batería?</b>
                  <small>Si la batería no puede retirarse, selecciona Caja terrestre.</small>
                </span>
                <button onClick={() => setShipmentType("Caja terrestre")}>Sí, cambiar</button>
              </div>
            )}
          </section>
        </>
      )}

      {step === 4 && (
        <section className="msg-section manual-guide-form manual-confirmation">
          <div className="manual-show-client">
            <Icon name="screen_share" />
            <span>
              <small>MUÉSTRALE ESTA PANTALLA AL CLIENTE</small>
              <b>Revisa los datos y el precio</b>
            </span>
          </div>
          <div className="manual-route-summary">
            <span>
              <small>ORIGEN</small>
              <b>Santa Cruz</b>
            </span>
            <Icon name="arrow_forward" />
            <span>
              <small>DESTINO</small>
              <b>La Paz</b>
            </span>
          </div>
          <div className="manual-price-hero">
            <small>TOTAL DEL ENVÍO</small>
            <strong>Bs {total}</strong>
            <span>Servicio Estándar · entrega lunes 25/11</span>
          </div>
          <div className="manual-confirmation-details">
            <p>
              <span>Tipo</span>
              <b>{shipmentType}</b>
            </p>
            <p>
              <span>Categoría</span>
              <b>{category}</b>
            </p>
            <p>
              <span>Piezas</span>
              <b>1</b>
            </p>
            <p>
              <span>Peso tarifable</span>
              <b>{shipmentType === "Sobre" ? "0,3 kg" : "3,5 kg"}</b>
            </p>
          </div>
          <button
            className={`signature-pad ${signed ? "signed" : ""}`}
            onClick={() => setSigned(true)}
          >
            {signed ? (
              <>
                <span className="signature-stroke">Marco Quispe</span>
                <small>Conformidad registrada · toca para repetir</small>
              </>
            ) : (
              <>
                <Icon name="gesture" size={32} />
                <span>El remitente firma su conformidad aquí</span>
              </>
            )}
          </button>
          <p className="manual-terms">
            Acepto los datos, condiciones del servicio y el precio mostrado.
          </p>
        </section>
      )}

      {step === 5 && (
        <section className="msg-section manual-guide-form">
          <div className="manual-form-heading">
            <span>5</span>
            <div>
              <h2>Registrar cobro</h2>
              <p>Selecciona cómo pagará el envío.</p>
            </div>
          </div>
          <div className="manual-payment-total">
            <span>TOTAL A COBRAR</span>
            <strong>Bs {total}</strong>
          </div>
          <div className="manual-payment-methods">
            {[
              ["Efectivo", "payments"],
              ["QR", "qr_code_2"],
              ["Cupón", "confirmation_number"],
              ["Por cobrar", "request_quote"],
            ].map((item) => (
              <button
                className={payment === item[0] ? "active" : ""}
                onClick={() => setPayment(item[0] as typeof payment)}
                key={item[0]}
              >
                <Icon name={item[1]} />
                {item[0]}
              </button>
            ))}
          </div>
          {payment === "Efectivo" && (
            <div className="manual-cash-payment">
              <Field label="Efectivo recibido (Bs)" value="100,00" />
              <p>
                <span>Cambio</span>
                <strong>Bs {shipmentType === "Caja aérea" ? "25,00" : "38,00"}</strong>
              </p>
            </div>
          )}
          {payment === "QR" && (
            <div className="manual-qr-payment">
              <Icon name="qr_code_2" size={122} />
              <b>El cliente escanea este QR</b>
              <small>Pago confirmado automáticamente</small>
            </div>
          )}
          {payment === "Cupón" && (
            <div className="manual-coupon-payment">
              <Icon name="confirmation_number" />
              <input defaultValue="PREPAGO-100" />
              <button>Aplicar</button>
              <p>
                <span>Saldo disponible</span>
                <b>Bs 100,00</b>
              </p>
            </div>
          )}
          {payment === "Por cobrar" && (
            <div className="manual-collect-payment">
              <Icon name="info" />
              <span>
                <b>Pagará la destinataria</b>
                <small>
                  El monto aparecerá en su aviso de WhatsApp y en la ruta del mensajero.
                </small>
              </span>
            </div>
          )}
        </section>
      )}

      <div className="sticky-msg-actions">
        <button className="msg-secondary" onClick={step === 1 ? () => go("tablero") : back}>
          {step === 1 ? "Cancelar" : "Atrás"}
        </button>
        <button
          className="msg-primary"
          disabled={step === 4 && !signed}
          onClick={() => {
            if (step === 5) {
              notify(
                offline
                  ? "Guía guardada y pendiente de sincronización"
                  : "Guía registrada correctamente",
              );
            }
            next();
          }}
        >
          {step === 5 ? "Registrar guía" : "Continuar"} <Icon name="arrow_forward" />
        </button>
      </div>
    </>
  );
}

function OfficeCorrespondence({
  go,
  notify,
}: {
  go: (p: MsgPage) => void;
  notify: (s: string) => void;
}) {
  const [operation, setOperation] = useState<"pickup" | "handover">("pickup");
  const [method, setMethod] = useState<"theoretical" | "physical" | "random">("theoretical");
  const [count, setCount] = useState(16);
  const [sample, setSample] = useState(4);
  const [confirmed, setConfirmed] = useState(false);
  const [observation, setObservation] = useState(false);
  const expected = operation === "pickup" ? 18 : 12;

  const reset = (next: "pickup" | "handover") => {
    setOperation(next);
    setMethod("theoretical");
    setCount(next === "pickup" ? 16 : 10);
    setSample(4);
    setConfirmed(false);
  };

  return (
    <>
      <div className="office-operation-tabs">
        <button className={operation === "pickup" ? "active" : ""} onClick={() => reset("pickup")}>
          <Icon name="download" />
          <span>
            <b>Retirar para entrega</b>
            <small>Recibir de la oficina</small>
          </span>
        </button>
        <button
          className={operation === "handover" ? "active" : ""}
          onClick={() => reset("handover")}
        >
          <Icon name="upload" />
          <span>
            <b>Entregar a oficina</b>
            <small>Cerrar minidespacho</small>
          </span>
        </button>
      </div>

      <section className="msg-section mobile-mini-dispatch">
        <div>
          <span>
            <Icon name={operation === "pickup" ? "route" : "inventory_2"} />
          </span>
          <div>
            <small>
              {operation === "pickup" ? "PREPARADO POR STAGELOG" : "GENERADO EN TU CELULAR"}
            </small>
            <b className="mono">
              {operation === "pickup" ? "MIN-SCZ-Z07-0042" : "MIN-JM-SCZ-00218"}
            </b>
            <p>
              {operation === "pickup"
                ? "Zona Equipetrol · salida 06:30"
                : "Recojos y pendientes · playa SCZ"}
            </p>
          </div>
        </div>
        <Status tone={confirmed ? "green" : "blue"}>
          {confirmed ? "Confirmado" : `${expected} piezas`}
        </Status>
      </section>

      {operation === "handover" && (
        <section className="msg-section handover-summary">
          <h3>Correspondencia a entregar</h3>
          <div>
            <span>
              <b>9</b>
              <small>Recojos</small>
            </span>
            <span>
              <b>2</b>
              <small>No entregadas</small>
            </span>
            <span>
              <b>1</b>
              <small>Observada</small>
            </span>
          </div>
          <button
            className={observation ? "active" : ""}
            onClick={() => setObservation(!observation)}
          >
            <Icon name="battery_alert" />
            <span>
              <b>BCP-00012418 · Composición dudosa</b>
              <small>Sobre y caja con batería dentro de la misma guía</small>
            </span>
            <Icon name={observation ? "check_circle" : "add_circle"} />
          </button>
          {observation && (
            <label>
              Observación para central
              <textarea
                rows={2}
                defaultValue="Cliente informa que la caja contiene batería. Revisar y reclasificar antes de consolidar."
              />
            </label>
          )}
        </section>
      )}

      <section className="msg-section">
        <div className="section-line">
          <h3>Tipo de validación</h3>
          <b>{operation === "pickup" ? "Antes de cargar" : "Antes de entregar"}</b>
        </div>
        <div className="mobile-reception-methods">
          {[
            ["theoretical", "fact_check", "Teórica", "Tomo el despacho completo"],
            ["physical", "qr_code_scanner", "Física", "Leo todas las piezas"],
            ["random", "casino", "Aleatoria", "Valido una muestra"],
          ].map((item) => (
            <button
              className={method === item[0] ? "active" : ""}
              key={item[0]}
              onClick={() => {
                setMethod(item[0] as "theoretical" | "physical" | "random");
                setConfirmed(false);
              }}
            >
              <Icon name={item[1]} />
              <span>
                <b>{item[2]}</b>
                <small>{item[3]}</small>
              </span>
              <Icon name={method === item[0] ? "radio_button_checked" : "radio_button_unchecked"} />
            </button>
          ))}
        </div>
      </section>

      {method === "theoretical" && (
        <section className="msg-section theoretical-mobile-receipt">
          <span>
            <Icon name="done_all" size={34} />
          </span>
          <div>
            <b>Confirmación rápida</b>
            <p>
              Aceptas las {expected} piezas declaradas en el minidespacho sin una lectura
              individual.
            </p>
          </div>
        </section>
      )}

      {method === "physical" && (
        <section className="msg-section physical-mobile-receipt">
          <div className="unload-progress">
            <div>
              <span>Piezas verificadas</span>
              <strong>
                {count} de {expected}
              </strong>
            </div>
            <div>
              <i style={{ width: `${(count / expected) * 100}%` }} />
            </div>
          </div>
          <button
            className={count === expected ? "complete" : ""}
            onClick={() => setCount(Math.min(expected, count + 1))}
          >
            <Icon name={count === expected ? "check_circle" : "qr_code_scanner"} size={32} />
            <span>
              <b>{count === expected ? "Lectura completa" : "Escanear siguiente pieza"}</b>
              <small>
                {count === expected
                  ? "Todo coincide con el minidespacho"
                  : `Faltan ${expected - count} piezas por validar`}
              </small>
            </span>
          </button>
        </section>
      )}

      {method === "random" && (
        <section className="msg-section random-mobile-receipt">
          <div>
            <Icon name="casino" />
            <span>
              <b>Muestra automática: 5 piezas</b>
              <small>El sistema elige piezas de diferentes zonas y tipos.</small>
            </span>
          </div>
          <div className="random-sample-codes">
            {[
              "BCP-00012502-1/1",
              "BCP-00012496-1/2",
              "BCP-00012492-1/1",
              "BCP-00012487-1/1",
              "BCP-00012475-2/2",
            ].map((piece, index) => (
              <span className={sample > index ? "read" : ""} key={piece}>
                <Icon name={sample > index ? "check_circle" : "radio_button_unchecked"} />
                <b className="mono">{piece}</b>
              </span>
            ))}
          </div>
          <button onClick={() => setSample(Math.min(5, sample + 1))} disabled={sample === 5}>
            <Icon name="qr_code_scanner" />
            {sample === 5 ? "Muestra validada" : "Leer pieza seleccionada"}
          </button>
        </section>
      )}

      <div className="sticky-msg-actions">
        <button className="msg-secondary" onClick={() => go("tablero")}>
          Cancelar
        </button>
        <button
          className="msg-primary"
          disabled={
            confirmed ||
            (method === "physical" && count < expected) ||
            (method === "random" && sample < 5)
          }
          onClick={() => {
            setConfirmed(true);
            notify(
              operation === "pickup"
                ? `Minidespacho recibido por validación ${method}`
                : "Minidespacho entregado a oficina para confirmación en StageLOG",
            );
          }}
        >
          <Icon name={operation === "pickup" ? "download_done" : "outbox"} />
          {confirmed
            ? "Confirmado"
            : operation === "pickup"
              ? "Recibir y cargar vehículo"
              : "Entregar minidespacho a oficina"}
        </button>
      </div>
    </>
  );
}

function MessengerLabels({
  notify,
  go,
}: {
  notify: (s: string) => void;
  go?: (p: MsgPage) => void;
}) {
  const [printing, setPrinting] = useState(false);
  const [printed, setPrinted] = useState(false);
  const print = () => {
    setPrinting(true);
    setTimeout(() => {
      setPrinting(false);
      setPrinted(true);
      notify("Sticker impreso correctamente");
    }, 600);
  };
  return (
    <>
      <section className="msg-section mobile-printer-card">
        <span>
          <Icon name="print" />
        </span>
        <div>
          <small>IMPRESORA VINCULADA</small>
          <b>Zebra ZQ320 · PRN-JM-04</b>
          <p>
            <i /> Conectada por Bluetooth · batería 78%
          </p>
        </div>
        <button>
          <Icon name="settings" />
        </button>
      </section>
      <section className="msg-section">
        <div className="section-line">
          <h3>Sticker de pieza</h3>
          <b>10 × 15 cm</b>
        </div>
        <div className="mobile-label-preview">
          <header>
            <b>BCP</b>
            <strong>LPZ · CBB · SCZ</strong>
          </header>
          <div className="label-barcode">
            <i />
            <i />
            <i />
            <i />
            <i />
            <i />
            <i />
            <i />
            <i />
            <i />
          </div>
          <b className="mono">BCP-00012389-1/1</b>
          <div className="label-recipient">
            <span>DESTINATARIA</span>
            <strong>ANA FLORES</strong>
            <p>Calle Los Pinos 245 · Equipetrol</p>
            <small>Ref. Edificio Torre Sol, puerta de vidrio</small>
          </div>
          <div className="label-meta">
            <p>
              <span>Servicio</span>
              <b>ESTÁNDAR</b>
            </p>
            <p>
              <span>Peso</span>
              <b>0,30 kg</b>
            </p>
            <p>
              <span>Fecha</span>
              <b>21/11/2026</b>
            </p>
            <Icon name="qr_code_2" size={54} />
          </div>
        </div>
      </section>
      <section className="msg-section label-print-options">
        <label>
          <span>Cantidad de copias</span>
          <select>
            <option>1 copia</option>
            <option>2 copias</option>
          </select>
        </label>
        <label>
          <span>Tamaño</span>
          <select>
            <option>10 × 15 cm</option>
            <option>10 × 10 cm</option>
          </select>
        </label>
        {printed && (
          <div>
            <Icon name="check_circle" />
            <span>
              <b>Impresión completada</b>
              <small>1 sticker · hace unos segundos</small>
            </span>
          </div>
        )}
        <button
          className="printer-fallback"
          onClick={() => (go ? go("sin-impresora") : notify("Abriendo contingencia de impresión"))}
        >
          <Icon name="print_disabled" /> No puedo imprimir
        </button>
      </section>
      <div className="sticky-msg-actions single">
        <button className="msg-primary" disabled={printing} onClick={print}>
          <Icon name={printing ? "progress_activity" : "print"} />
          {printing ? "Imprimiendo…" : "Imprimir sticker"}
        </button>
      </div>
    </>
  );
}

function CentralChat({ notify }: { notify: (s: string) => void }) {
  const [sent, setSent] = useState(false);
  return (
    <div className="central-chat">
      <div className="central-contact">
        <span>
          PG
          <i />
        </span>
        <div>
          <b>Central SCZ</b>
          <small>Patricia Gutiérrez · En línea</small>
        </div>
        <button>
          <Icon name="call" />
        </button>
      </div>
      <div className="chat-notice">
        <Icon name="lock" size={16} /> Canal interno entre mensajero y central
      </div>
      <div className="central-messages">
        <div className="chat-day">Hoy</div>
        <div className="central-bubble incoming">
          <b>Patricia · Central</b>
          <p>Juan, retira la guía BCP-00012377 de tu carga. El destinatario cambió la fecha.</p>
          <small>09:38</small>
        </div>
        <div className="central-bubble outgoing">
          <p>Entendido. La devuelvo a la zona de salidas.</p>
          <small>09:40 ✓✓</small>
        </div>
        <div className="central-bubble incoming">
          <b>Patricia · Central</b>
          <p>Confirma también si recibiste las dos piezas de Ana Flores.</p>
          <small>09:42</small>
        </div>
        {sent && (
          <div className="central-bubble outgoing">
            <p>Sí, ambas piezas están cargadas y verificadas.</p>
            <small>Ahora ✓</small>
          </div>
        )}
      </div>
      <div className="quick-replies">
        <button onClick={() => setSent(true)}>Carga confirmada</button>
        <button onClick={() => setSent(true)}>Necesito apoyo</button>
        <button onClick={() => setSent(true)}>Llamar al cliente</button>
      </div>
      <div className="central-chat-input">
        <button>
          <Icon name="add_circle" />
        </button>
        <input
          placeholder="Mensaje a central..."
          onKeyDown={(e) => {
            if (e.key === "Enter") {
              setSent(true);
              notify("Mensaje enviado a central");
            }
          }}
        />
        <button
          onClick={() => {
            setSent(true);
            notify("Mensaje enviado a central");
          }}
        >
          <Icon name="send" />
        </button>
      </div>
      <div className="whatsapp-separation">
        <Icon name="info" size={17} />
        <span>
          Para hablar con el cliente usa el botón <b>WhatsApp</b> dentro del detalle de la parada.
        </span>
      </div>
    </div>
  );
}

function StopDetail({ go }: { go: (p: MsgPage) => void }) {
  return (
    <>
      <div className="stop-window">
        <span>ENTREGA · PARADA 8</span>
        <b>
          <Icon name="schedule" /> En ventana · 10:00–12:00
        </b>
      </div>
      <section className="msg-section recipient">
        <div className="recipient-head">
          <span className="contact-avatar c0">AF</span>
          <div>
            <h2>Ana Flores</h2>
            <p>Destinataria</p>
          </div>
          <Status tone="purple">Valioso</Status>
        </div>
        <div className="address-block">
          <Icon name="location_on" />
          <div>
            <b>Calle Los Pinos 245</b>
            <p>Equipetrol, Santa Cruz</p>
            <small>Edificio Torre Sol, puerta de vidrio</small>
          </div>
        </div>
        <div className="contact-actions">
          <button>
            <Icon name="call" />
            <span>Llamar</span>
          </button>
          <button>
            <Icon name="chat" />
            <span>WhatsApp</span>
          </button>
          <button>
            <Icon name="navigation" />
            <span>Navegar</span>
          </button>
        </div>
      </section>
      <section className="msg-section instruction">
        <div>
          <Icon name="info" />
          <div>
            <b>Instrucciones</b>
            <p>Dejar con portería si no respondo. Tocar el timbre 3B.</p>
          </div>
          <button>
            <Icon name="play_circle" />
          </button>
        </div>
      </section>
      <section className="msg-section">
        <div className="section-line">
          <h3>Piezas a entregar</h3>
          <b>2 piezas</b>
        </div>
        {["BCP-00012345-1/2", "BCP-00012345-2/2"].map((p, i) => (
          <div className="piece-row" key={p}>
            <span>
              <Icon name={i ? "package_2" : "inventory_2"} />
            </span>
            <div>
              <b className="mono">{p}</b>
              <small>{i ? "Caja · 1,5 kg" : "Caja · 2,0 kg"}</small>
            </div>
            <Icon name="check_circle" />
          </div>
        ))}
      </section>
      <section className="msg-section collection-alert">
        <Icon name="payments" />
        <div>
          <b>Cobro contra entrega</b>
          <strong>Bs 1.200,00</strong>
          <small>Acepta efectivo o QR</small>
        </div>
      </section>
      <div className="sticky-msg-actions">
        <button className="msg-secondary" onClick={() => go("tablero")}>
          No se pudo entregar
        </button>
        <button className="msg-primary" onClick={() => go("scanner")}>
          <Icon name="qr_code_scanner" /> Entregar
        </button>
      </div>
    </>
  );
}

function Scanner({ go }: { go: (p: MsgPage) => void }) {
  const [count, setCount] = useState(0);
  const scan = () => {
    if (count < 2) setCount(count + 1);
    else go("entrega");
  };
  return (
    <div className="scanner-screen" onClick={scan}>
      <div className="camera-noise" />
      <div className="scanner-top">
        <span>
          <Icon name="qr_code_scanner" /> {count} de 2 piezas
        </span>
        <button>
          <Icon name="flashlight_on" />
        </button>
      </div>
      <div className={`scan-frame ${count > 0 ? "success" : ""}`}>
        <i />
        <i />
        <i />
        <i />
        {count > 0 && (
          <span>
            <Icon name="check" size={38} />
          </span>
        )}
      </div>
      <p>
        {count === 0
          ? "Apunta al código de la primera pieza"
          : count === 1
            ? "Pieza correcta. Escanea la segunda"
            : "Lectura completada"}
      </p>
      <div className="scan-list">
        {["BCP-00012345-1/2", "BCP-00012345-2/2"].map((p, i) => (
          <div className={count > i ? "read" : ""} key={p}>
            <Icon name={count > i ? "check_circle" : "radio_button_unchecked"} />
            <span className="mono">{p}</span>
          </div>
        ))}
      </div>
      <button className="manual-code">
        <Icon name="keyboard" /> Escribir código manualmente
      </button>
      <small className="scan-hint">Toca la pantalla para simular una lectura</small>
    </div>
  );
}

function Delivery({ go }: { go: (p: MsgPage) => void }) {
  const [receiver, setReceiver] = useState("Ana Flores");
  const [deliveryStep, setDeliveryStep] = useState<"receiver" | "evidence">("receiver");
  const [photoTaken, setPhotoTaken] = useState(false);
  const [photoType, setPhotoType] = useState("Persona que recibe");
  const [signed, setSigned] = useState(false);
  return (
    <>
      <div className="mini-stepper">
        <span className={deliveryStep === "receiver" ? "active" : "done"}>
          {deliveryStep === "evidence" ? <Icon name="check" size={17} /> : "1"}
        </span>
        <i />
        <span className={deliveryStep === "evidence" ? "active" : ""}>2</span>
        <i />
        <span>3</span>
        <small>Receptor</small>
        <small>Evidencia</small>
        <small>Cobro</small>
      </div>
      {deliveryStep === "receiver" ? (
        <>
          <section className="msg-section">
            <h2>¿Quién recibe?</h2>
            <p className="sub">Selecciona a la persona que recibe las 2 piezas.</p>
            {[
              "Ana Flores|Destinataria · CI obligatorio",
              "Rosa Vaca|Persona autorizada · Vecina",
              "Otra persona|Registrar sus datos",
            ].map((r) => {
              const [a, b] = r.split("|");
              return (
                <button
                  className={`receiver-option ${receiver === a ? "active" : ""}`}
                  onClick={() => setReceiver(a)}
                  key={a}
                >
                  <span>
                    <Icon
                      name={
                        a === "Ana Flores"
                          ? "person"
                          : a === "Rosa Vaca"
                            ? "how_to_reg"
                            : "person_add"
                      }
                    />
                  </span>
                  <div>
                    <b>{a}</b>
                    <small>{b}</small>
                  </div>
                  <Icon name={receiver === a ? "radio_button_checked" : "radio_button_unchecked"} />
                </button>
              );
            })}
          </section>
          <section className="msg-section">
            <h3>Verifica su identidad</h3>
            <label className="msg-input">
              <span>Número de CI</span>
              <input defaultValue="7845123 SC" />
              <Icon name="verified" />
            </label>
            <div className="secure-note">
              <Icon name="shield" />
              <span>Este envío es Valioso. Solo puede recibirlo la destinataria con su CI.</span>
            </div>
          </section>
          <div className="sticky-msg-actions single">
            <button className="msg-primary" onClick={() => setDeliveryStep("evidence")}>
              Continuar a evidencia <Icon name="arrow_forward" />
            </button>
          </div>
        </>
      ) : (
        <>
          <section className="msg-section delivery-evidence-head">
            <h2>Evidencia de entrega</h2>
            <p>Registra la foto, observaciones y firma de quien recibe.</p>
          </section>
          <section className="msg-section">
            <div className="evidence-title">
              <span>
                <Icon name="photo_camera" />
              </span>
              <div>
                <h3>Foto de entrega *</h3>
                <p>Fotografía a quien recibe o la puerta de la casa con el paquete visible.</p>
              </div>
            </div>
            <div className="delivery-photo-types">
              {[
                ["Persona que recibe", "person"],
                ["Puerta con el paquete", "door_front"],
              ].map((item) => (
                <button
                  className={photoType === item[0] ? "active" : ""}
                  onClick={() => setPhotoType(item[0])}
                  key={item[0]}
                >
                  <Icon name={item[1]} />
                  {item[0]}
                </button>
              ))}
            </div>
            <button
              className={`delivery-photo ${photoTaken ? "taken" : ""}`}
              onClick={() => setPhotoTaken(true)}
            >
              {photoTaken ? (
                <>
                  <div className="photo-preview">
                    <Icon name="person_pin_circle" size={48} />
                    <span>
                      <Icon name="check_circle" /> Foto guardada
                    </span>
                  </div>
                  <b>Foto de Ana con el paquete</b>
                  <small>Toca para volver a tomar</small>
                </>
              ) : (
                <>
                  <span>
                    <Icon name="add_a_photo" size={30} />
                  </span>
                  <b>Tomar foto con el celular</b>
                  <small>La persona o la puerta y el paquete deben verse claramente.</small>
                </>
              )}
            </button>
          </section>
          <section className="msg-section">
            <div className="delivery-note-chips">
              {["Recibió el portero", "Paquete con golpe externo", "Sin novedad"].map((item) => (
                <button key={item}>{item}</button>
              ))}
            </div>
            <label className="delivery-observations">
              <span>Observaciones de la entrega</span>
              <textarea
                rows={3}
                placeholder="Ej. Recibió personalmente. Paquete entregado sin daños."
              />
              <small>Opcional · máximo 250 caracteres</small>
            </label>
          </section>
          <section className="msg-section">
            <div className="evidence-title">
              <span>
                <Icon name="draw" />
              </span>
              <div>
                <h3>Firma de quien recibe *</h3>
                <p>Solicita a {receiver} que firme en la pantalla.</p>
              </div>
            </div>
            <button
              className={`signature-pad ${signed ? "signed" : ""}`}
              onClick={() => setSigned(true)}
            >
              {signed ? (
                <>
                  <span className="signature-stroke">Ana Flores</span>
                  <small>Firma registrada · Toca para repetir</small>
                </>
              ) : (
                <>
                  <Icon name="gesture" size={32} />
                  <span>Firma aquí con el dedo</span>
                </>
              )}
            </button>
          </section>
          {(!photoTaken || !signed) && (
            <div className="evidence-required">
              <Icon name="info" size={18} /> Completa la foto y la firma para continuar.
            </div>
          )}
          <div className="sticky-msg-actions">
            <button className="msg-secondary" onClick={() => setDeliveryStep("receiver")}>
              Atrás
            </button>
            <button
              className="msg-primary"
              disabled={!photoTaken || !signed}
              onClick={() => go("cobro")}
            >
              Continuar al cobro <Icon name="arrow_forward" />
            </button>
          </div>
        </>
      )}
    </>
  );
}

function Collection({ go, notify }: { go: (p: MsgPage) => void; notify: (s: string) => void }) {
  const [method, setMethod] = useState("QR");
  const finish = () => {
    notify("Entrega registrada y sincronizada");
    go("tablero");
  };
  return (
    <>
      <div className="amount-hero">
        <small>TOTAL A COBRAR</small>
        <strong>Bs 1.200,00</strong>
        <span>Valor de mercadería contra entrega</span>
      </div>
      <section className="msg-section">
        <h3>Medio de pago</h3>
        <div className="method-toggle">
          <button className={method === "QR" ? "active" : ""} onClick={() => setMethod("QR")}>
            <Icon name="qr_code_2" />
            QR
          </button>
          <button
            className={method === "Efectivo" ? "active" : ""}
            onClick={() => setMethod("Efectivo")}
          >
            <Icon name="payments" />
            Efectivo
          </button>
          <button className={method === "Cupón" ? "active" : ""} onClick={() => setMethod("Cupón")}>
            <Icon name="confirmation_number" />
            Cupón
          </button>
        </div>
        {method === "QR" ? (
          <div className="qr-box">
            <div className="fake-qr">
              <Icon name="qr_code_2" size={150} />
            </div>
            <b>El cliente debe escanear este QR</b>
            <p>Esperando confirmación del pago...</p>
            <span>
              <i /> QR válido por 09:42
            </span>
          </div>
        ) : method === "Efectivo" ? (
          <div className="cash-box">
            <Field label="Monto recibido (Bs)" value="1.200,00" />
            <div>
              <span>Cambio</span>
              <strong>Bs 0,00</strong>
            </div>
          </div>
        ) : (
          <div className="coupon-widget">
            <div>
              <input defaultValue="SCB-REGALO-50" aria-label="Código de cupón" />
              <button onClick={() => notify("Cupón aplicado")}>Aplicar</button>
            </div>
            <p>
              <Icon name="check_circle" />
              <span>
                <b>Bs 50,00 cubiertos</b>
                <small>Saldo restante: Bs 1.150,00 · paga con QR</small>
              </span>
              <button>Quitar</button>
            </p>
          </div>
        )}
      </section>
      <div className="sticky-msg-actions single">
        <button className="msg-primary" onClick={finish}>
          <Icon name="check_circle" /> Confirmar pago y entrega
        </button>
      </div>
    </>
  );
}

function PickupBag({ go, notify }: { go: (p: MsgPage) => void; notify: (s: string) => void }) {
  const [accepted, setAccepted] = useState(false);
  return (
    <>
      <div className="bag-counter">
        <div>
          <b>Recojos disponibles</b>
          <p>Dentro de 4 km de tu ubicación</p>
        </div>
        <span>
          3 de 5<small>aceptados</small>
        </span>
      </div>
      <div className="mini-map">
        <div className="map-roads" />
        <span className="courier-pin">
          <Icon name="two_wheeler" />
        </span>
        {[1, 2, 3].map((n, i) => (
          <span className={`map-stop ms${i}`} key={n}>
            {n}
          </span>
        ))}
      </div>
      {[
        ["Tienda Kantuta SRL", "1,2 km", "3 bultos · 10:00–12:00"],
        ["Farmacia Vida", "2,4 km", "1 bulto · Antes de 13:00"],
        ["Textiles Oriente", "3,1 km", "5 bultos · 14:00–16:00"],
      ].map((r, i) => (
        <section className="pickup-task" key={r[0]}>
          <span className="order-num">{i + 1}</span>
          <div>
            <b>{r[0]}</b>
            <p>
              <Icon name="near_me" size={17} />
              {r[1]} · Equipetrol
            </p>
            <small>{r[2]}</small>
          </div>
          <div className="pickup-task-actions">
            <button onClick={() => go("observar")}>Observar</button>
            <button
              disabled={accepted && i === 0}
              onClick={() => {
                setAccepted(true);
                notify("Recojo agregado a tu ruta");
              }}
            >
              {accepted && i === 0 ? "Aceptado" : "Aceptar"}
            </button>
          </div>
        </section>
      ))}
    </>
  );
}

function ObserveShipment({
  go,
  notify,
}: {
  go: (p: MsgPage) => void;
  notify: (s: string) => void;
}) {
  const [reason, setReason] = useState("Contenido solo terrestre");
  const [photo, setPhoto] = useState(false);
  return (
    <>
      <div className="msg-context-banner">
        <Icon name="inventory_2" />
        <span>
          <small>PIEZA EN RECOJO</small>
          <b className="mono">BCP-00012542-1/1</b>
          <p>Electrónicos · Caja aérea · 3,5 kg</p>
        </span>
      </div>
      <section className="msg-section">
        <h2>¿Qué observaste?</h2>
        <p className="sub">La central revisará la pieza antes de consolidarla.</p>
        <div className="observe-reasons">
          {[
            "Contenido solo terrestre",
            "Tipo de envío incorrecto",
            "Categoría incorrecta",
            "Peso o medidas",
            "Embalaje",
            "Artículo prohibido",
            "Paquete dañado",
          ].map((item) => (
            <button
              className={reason === item ? "active" : ""}
              onClick={() => setReason(item)}
              key={item}
            >
              <Icon name={reason === item ? "radio_button_checked" : "radio_button_unchecked"} />
              {item}
            </button>
          ))}
        </div>
      </section>
      <section className="msg-section">
        <button
          className={`observation-photo ${photo ? "done" : ""}`}
          onClick={() => setPhoto(true)}
        >
          <Icon name={photo ? "check_circle" : "add_a_photo"} size={30} />
          <span>
            <b>{photo ? "Foto de la observación guardada" : "Tomar foto obligatoria"}</b>
            <small>Muestra el contenido, daño o embalaje observado.</small>
          </span>
        </button>
        <label className="delivery-observations">
          <span>Detalle</span>
          <textarea
            defaultValue="La caja contiene una batería integrada; requiere transporte terrestre."
            rows={3}
          />
        </label>
      </section>
      <div className="sticky-msg-actions">
        <button className="msg-secondary" onClick={() => go("recojos")}>
          Cancelar
        </button>
        <button
          className="msg-primary"
          disabled={!photo}
          onClick={() => {
            notify(`Observación enviada: ${reason}`);
            go("recojos");
          }}
        >
          Enviar observación
        </button>
      </div>
    </>
  );
}

function MobileCounter({ go, notify }: { go: (p: MsgPage) => void; notify: (s: string) => void }) {
  const [offline, setOffline] = useState(false);
  const [created, setCreated] = useState(false);
  if (created)
    return (
      <div className="msg-success counter-success">
        <span>
          <Icon name="check_circle" size={58} />
        </span>
        <h2>Guía registrada</h2>
        <b className="mono">BCP-E000000150-3</b>
        <p>
          {offline
            ? "Guardada en el dispositivo para sincronizar."
            : "Registrada e impresa correctamente."}
        </p>
        <button className="msg-primary" onClick={() => setCreated(false)}>
          Registrar otra
        </button>
        <button className="msg-secondary" onClick={() => go("despacho-dia")}>
          Ir al despacho
        </button>
      </div>
    );
  return (
    <>
      <div className={`offline-counter-banner ${offline ? "active" : ""}`}>
        <Icon name={offline ? "cloud_off" : "cloud_done"} />
        <span>
          <b>{offline ? "Sin conexión" : "Conectado"}</b>
          <small>La guía se guarda y se envía al volver la señal.</small>
        </span>
        <button onClick={() => setOffline(!offline)}>Cambiar</button>
      </div>
      <section className="msg-section counter-form">
        <label className="msg-input">
          <span>Carnet del remitente</span>
          <input defaultValue="6543210 LP" />
          <Icon name="search" />
        </label>
        <div className="counter-client">
          <b>Marco Quispe</b>
          <small>+591 71234567 · cliente encontrado</small>
        </div>
        <label className="msg-input">
          <span>Destinataria</span>
          <input defaultValue="Ana Flores · +591 76543298" />
          <Icon name="person" />
        </label>
        <div className="counter-cities">
          {["LPZ", "CBB", "SCZ", "SRE"].map((city) => (
            <button className={city === "LPZ" ? "active" : ""} key={city}>
              {city}
            </button>
          ))}
        </div>
        <div className="counter-choice">
          <button className="active">
            <Icon name="mail" />
            Sobre
          </button>
          <button>
            <Icon name="flight" />
            Caja aérea
          </button>
          <button>
            <Icon name="local_shipping" />
            Caja terrestre
          </button>
        </div>
        <div className="counter-grid">
          <Field label="Piezas" value="1" />
          <Field label="Peso kg" value="0,4" />
        </div>
        <div className="counter-choice small">
          <button className="active">Normal</button>
          <button>Frágil</button>
          <button>Electrónicos</button>
        </div>
        <label className="msg-input">
          <span>Servicio y pago</span>
          <input defaultValue="Estándar · Efectivo · Bs 38,00" />
          <Icon name="payments" />
        </label>
        <button className="scan-book">
          <Icon name="qr_code_scanner" /> Escanear talonario prenumerado
        </button>
      </section>
      <div className="sticky-msg-actions single">
        <button
          className="msg-primary"
          onClick={() => {
            setCreated(true);
            notify("Guía de mostrador registrada");
          }}
        >
          <Icon name="print" /> Registrar e imprimir
        </button>
      </div>
    </>
  );
}

function MobileDispatch({ go, notify }: { go: (p: MsgPage) => void; notify: (s: string) => void }) {
  const [count, setCount] = useState(3);
  const [issued, setIssued] = useState(false);
  return (
    <>
      <div className="msg-tabs">
        <button className="active">Despacho</button>
        <button onClick={() => notify("Abriendo caja")}>Caja</button>
      </div>
      <section className="msg-section">
        <div className="section-line">
          <h2>Guías del día</h2>
          <b>8 guías</b>
        </div>
        {[
          ["LPZ", "4 guías", "6 piezas"],
          ["CBB", "3 guías", "4 piezas"],
          ["SRE", "1 guía", "1 pieza"],
        ].map((row) => (
          <div className="dispatch-destination" key={row[0]}>
            <strong>{row[0]}</strong>
            <span>
              <b>{row[1]}</b>
              <small>{row[2]}</small>
            </span>
            <Icon name="check_circle" />
          </div>
        ))}
        <button className="scan-book">
          <Icon name="auto_awesome" /> Armar manifiestos automáticos
        </button>
      </section>
      <section className="msg-section parcel-counter">
        <small>CONTEO DE BULTOS</small>
        <p>
          <button onClick={() => setCount(Math.max(0, count - 1))}>−</button>
          <strong>{count}</strong>
          <button onClick={() => setCount(count + 1)}>+</button>
        </p>
        <b>Entrego {count} bultos</b>
        <span className={count === 4 ? "ok" : "bad"}>Esperado: 4 · Contado: {count}</span>
      </section>
      <section className="msg-section">
        <label className="msg-input">
          <span>Transportista y boleta</span>
          <input defaultValue="Trans Copacabana · Bol. 88421" />
          <Icon name="local_shipping" />
        </label>
      </section>
      <div className="sticky-msg-actions">
        <button className="msg-secondary" onClick={() => notify("PDF compartido por WhatsApp")}>
          <Icon name="share" /> PDF
        </button>
        <button
          className="msg-primary"
          disabled={count !== 4 || issued}
          onClick={() => {
            setIssued(true);
            notify("Despacho emitido");
          }}
        >
          {issued ? "Emitido" : "Emitir despacho"}
        </button>
      </div>
    </>
  );
}

function NoPrinter({ go, notify }: { go: (p: MsgPage) => void; notify: (s: string) => void }) {
  const [mode, setMode] = useState<"kit" | "manual">("kit");
  const [confirmed, setConfirmed] = useState(false);
  return (
    <>
      <section className="msg-section">
        <h2>¿Qué ocurrió?</h2>
        <div className="reason-chips">
          {["Sin batería", "Sin papel", "Bluetooth", "Dañada"].map((r) => (
            <button key={r}>{r}</button>
          ))}
        </div>
      </section>
      <section className="msg-section contingency-options">
        <button className={mode === "kit" ? "active" : ""} onClick={() => setMode("kit")}>
          <Icon name="confirmation_number" />
          <span>
            <b>Usar sticker de mi kit</b>
            <small>Rollo asignado: KIT-JM-004 · 38 disponibles</small>
          </span>
        </button>
        <button className={mode === "manual" ? "active" : ""} onClick={() => setMode("manual")}>
          <Icon name="edit" />
          <span>
            <b>Escribir a mano</b>
            <small>Requiere foto obligatoria del paquete</small>
          </span>
        </button>
      </section>
      {mode === "kit" ? (
        <section className="msg-section kit-instruction">
          <div>
            <Icon name="looks_one" />
            <span>
              <b>Pega el sticker prenumerado</b>
              <small>Usa el siguiente de tu rollo.</small>
            </span>
          </div>
          <strong className="mono">BCP-E000000150-3</strong>
          <button className={confirmed ? "confirmed" : ""} onClick={() => setConfirmed(true)}>
            <Icon name={confirmed ? "check_circle" : "qr_code_scanner"} />
            {confirmed ? "Sticker vinculado" : "Pegar y escanear"}
          </button>
        </section>
      ) : (
        <section className="msg-section handwritten-instruction">
          <small>ESCRIBE ESTO EN EL SOBRE</small>
          <strong>
            LPZ
            <br />
            12346-5
            <br />
            <span>1/1</span>
          </strong>
          <button onClick={() => setConfirmed(true)}>
            <Icon name={confirmed ? "check_circle" : "photo_camera"} />{" "}
            {confirmed ? "Foto guardada" : "Tomar foto obligatoria"}
          </button>
        </section>
      )}
      <button
        className="replacement-printer"
        onClick={() => notify("Solicitud de impresora enviada")}
      >
        <Icon name="support_agent" /> Solicitar impresora de repuesto
      </button>
      <div className="sticky-msg-actions single">
        <button className="msg-primary" disabled={!confirmed} onClick={() => go("etiquetas")}>
          Finalizar contingencia
        </button>
      </div>
    </>
  );
}

function DayClose({ notify }: { notify: (s: string) => void }) {
  const [done, setDone] = useState(false);
  const [closeStep, setCloseStep] = useState(1);
  const [downloaded, setDownloaded] = useState(8);
  const [cashConfirmed, setCashConfirmed] = useState(false);
  if (done)
    return (
      <div className="msg-success">
        <span>
          <Icon name="verified" size={58} />
        </span>
        <h2>Jornada cerrada</h2>
        <p>Buen trabajo, Juan. Completaste 17 entregas y 5 recojos.</p>
        <div>
          <b>+240</b>
          <small>puntos ganados</small>
        </div>
      </div>
    );
  return (
    <>
      <div className="close-summary">
        <span>
          <b>17</b>
          <small>Entregas</small>
        </span>
        <span>
          <b>5</b>
          <small>Recojos</small>
        </span>
        <span>
          <b>42 km</b>
          <small>Recorridos</small>
        </span>
      </div>
      <div className="close-stepper">
        {[
          ["1", "Descarga"],
          ["2", "Arqueo"],
          ["3", "Cierre"],
        ].map((step, index) => (
          <div
            className={closeStep === index + 1 ? "active" : closeStep > index + 1 ? "done" : ""}
            key={step[0]}
          >
            <span>{closeStep > index + 1 ? <Icon name="check" size={16} /> : step[0]}</span>
            <small>{step[1]}</small>
          </div>
        ))}
      </div>
      {closeStep === 1 && (
        <>
          <section className="msg-section">
            <div className="close-section-title">
              <span>
                <Icon name="qr_code_scanner" />
              </span>
              <div>
                <h2>Descarga con tu celular</h2>
                <p>Escanea cada pieza que estás devolviendo a la oficina.</p>
              </div>
            </div>
            <div className="unload-progress">
              <div>
                <span>Piezas descargadas</span>
                <strong>{downloaded} de 9</strong>
              </div>
              <div>
                <i style={{ width: `${(downloaded / 9) * 100}%` }} />
              </div>
            </div>
            <button
              className={`phone-scan-zone ${downloaded === 9 ? "complete" : ""}`}
              onClick={() => setDownloaded(9)}
            >
              <span>
                <Icon name={downloaded === 9 ? "check_circle" : "photo_camera"} size={34} />
              </span>
              <b>{downloaded === 9 ? "Descarga completa" : "Escanear pieza con la cámara"}</b>
              <small>
                {downloaded === 9
                  ? "Las 9 piezas fueron recibidas en oficina."
                  : "Falta BCP-00012377-1/1 · Toca para abrir la cámara"}
              </small>
            </button>
            <div className="last-unload-scan">
              <Icon name="inventory_2" />
              <div>
                <b className="mono">BCP-00012298-1/1</b>
                <small>Leída a las 18:42 · Recibida en SCZ</small>
              </div>
              <Icon name="check_circle" />
            </div>
          </section>
          <div className="sticky-msg-actions single">
            <button
              className="msg-primary"
              disabled={downloaded < 9}
              onClick={() => setCloseStep(2)}
            >
              Continuar al arqueo <Icon name="arrow_forward" />
            </button>
          </div>
        </>
      )}
      {closeStep === 2 && (
        <>
          <section className="msg-section">
            <div className="close-section-title">
              <span>
                <Icon name="payments" />
              </span>
              <div>
                <h2>Arqueo y entrega de efectivo</h2>
                <p>Confirma el dinero recaudado durante tu jornada.</p>
              </div>
            </div>
            <div className="cash-total">
              <span>Efectivo esperado</span>
              <strong>Bs 1.485,00</strong>
              <small>5 cobros registrados</small>
            </div>
            <div className="cash-breakdown">
              <p>
                <span>Contra entrega (COD)</span>
                <b>Bs 1.200,00</b>
              </p>
              <p>
                <span>Envíos por cobrar</span>
                <b>Bs 285,00</b>
              </p>
            </div>
            <div className="cash-denominations">
              {[
                ["Bs 200", "5"],
                ["Bs 100", "3"],
                ["Bs 50", "2"],
                ["Bs 20", "3"],
                ["Bs 10", "2"],
                ["Monedas", "5"],
              ].map((item) => (
                <label key={item[0]}>
                  <span>{item[0]}</span>
                  <input defaultValue={item[1]} inputMode="numeric" />
                </label>
              ))}
            </div>
            <label className="msg-input cash-count-input">
              <span>Efectivo contado por ti (Bs)</span>
              <input defaultValue="1.485,00" inputMode="decimal" />
              <Icon name="calculate" />
            </label>
            <div className="cash-difference ok">
              <span>Diferencia de caja</span>
              <strong>Bs 0,00</strong>
            </div>
          </section>
          <section className="msg-section cashier-card">
            <span className="driver-avatar">DA</span>
            <div>
              <small>ENTREGAR A</small>
              <b>Diego Arce</b>
              <p>Cajero · Sucursal SCZ</p>
            </div>
            <Icon name="verified_user" />
          </section>
          <label className="cash-handover-check">
            <input
              type="checkbox"
              checked={cashConfirmed}
              onChange={(event) => setCashConfirmed(event.target.checked)}
            />
            <span>
              <b>Entregué Bs 1.485,00 al cajero</b>
              <small>Estado: Esperando confirmación de caja.</small>
            </span>
          </label>
          <div className="sticky-msg-actions">
            <button className="msg-secondary" onClick={() => setCloseStep(1)}>
              Atrás
            </button>
            <button
              className="msg-primary"
              disabled={!cashConfirmed}
              onClick={() => setCloseStep(3)}
            >
              Confirmar arqueo <Icon name="arrow_forward" />
            </button>
          </div>
        </>
      )}
      {closeStep === 3 && (
        <>
          <section className="msg-section">
            <h3>Lista para finalizar</h3>
            {[
              ["inventory_2", "Descarga de pendientes", "9 de 9 piezas escaneadas", "check_circle"],
              ["payments", "Efectivo entregado", "Bs 1.485,00 · Sin diferencia", "check_circle"],
              ["speed", "Kilometraje final", "18.642 km", "check_circle"],
              ["sync", "Sincronización", "Todo sincronizado", "check_circle"],
            ].map((r) => (
              <div className="close-row" key={r[1]}>
                <span>
                  <Icon name={r[0]} />
                </span>
                <div>
                  <b>{r[1]}</b>
                  <small>{r[2]}</small>
                </div>
                <Icon name={r[3]} />
              </div>
            ))}
          </section>
          <div className="secure-note close-note">
            <Icon name="info" />
            <span>
              Al cerrar la jornada ya no podrás registrar eventos hasta iniciar una nueva.
            </span>
          </div>
          <div className="sticky-msg-actions single">
            <button
              className="msg-primary"
              onClick={() => {
                setDone(true);
                notify("Jornada cerrada correctamente");
              }}
            >
              Cerrar jornada <Icon name="logout" />
            </button>
          </div>
        </>
      )}
    </>
  );
}

export default App;
