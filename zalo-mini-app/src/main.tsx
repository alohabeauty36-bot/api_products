import { createRoot } from "react-dom/client";
import "zmp-ui/zaui.min.css";
import appConfig from "../app-config.json";
import { App } from "./app";
import "./app.css";

window.APP_CONFIG ??= appConfig;
createRoot(document.getElementById("app")!).render(<App />);
