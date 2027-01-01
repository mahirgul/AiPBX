"""Autonomous outbound call, IVR listener/DTMF navigator, and call transfer worker."""
from __future__ import annotations

import json
import logging
import queue
import re
import threading
import time
import uuid as uuid_mod
from typing import Any

from . import cloud_llm, cloud_stt
from .call_session import CallSession
from .voice_requests import Listener, SAMPLE_RATE
from .wav import pcm16_from_wav, wav_bytes

log = logging.getLogger("aipbx_ai.outbound_nav")
MAX_MENU_REPEATS = 2      # an announcement heard a fourth time: the navigator gives up
MAX_ACTIVE_JOBS = 4       # concurrent outbound ARI origination cap
MAX_PER_EXT_JOBS = 1      # concurrent active outbound jobs per requesting extension
_VALID_OUTBOUND_CTX = re.compile(r"^from-internal-(?:pbx|g[0-9]{1,4}|desktop-[0-9]{1,4})$")


def _clean_number(value: str) -> str:
    # Allow only dialable numeric/E.164 digits — reject '*'/'#' Asterisk feature codes.
    raw = str(value or "").strip()
    if "*" in raw or "#" in raw:
        return ""
    plus = "+" if raw.startswith("+") else ""
    digits = re.sub(r"[^0-9]", "", raw)[:20]
    return (plus + digits) if len(digits) >= 2 else ""


def _clean_outbound_context(value: str) -> str:
    ctx = str(value or "").strip()
    return ctx if _VALID_OUTBOUND_CTX.match(ctx) else "from-internal-pbx"


def _clean_ext(value: str) -> str:
    return re.sub(r"[^0-9]", "", str(value or ""))[:10]


def _clean_dtmf(value: str) -> str:
    return re.sub(r"[^0-9*#ABCDwW]", "", str(value or "").replace(",", "w"))[:32]


def parse_ivr_decision(raw: str) -> dict[str, str]:
    """Parses LLM JSON decision for an IVR step into {'action', 'digits'}."""
    data = cloud_llm.extract_json_object(raw, prefer_key="action")
    if not isinstance(data, dict):
        return {"action": "wait", "digits": ""}
    action = str(data.get("action") or "wait").lower()
    if action not in ("dtmf", "connected", "wait", "voicemail", "unreachable"):
        action = "wait"
    digits = _clean_dtmf(str(data.get("digits") or ""))
    if action == "dtmf" and not digits:
        action = "wait"
    return {"action": action, "digits": digits}


def decide_ivr_action(
    app_cfg: dict[str, Any] | None,
    transcript: str,
    goal: str,
    target_dtmf: str,
    history: list[str],
    app_id: int = 0,
    repeats: int = 0,
) -> dict[str, str]:
    """Decides whether to send DTMF, mark connected to a live person, give up (voicemail, unreachable
    number) or keep listening. `repeats`: how often this announcement was heard before (a looping menu)."""
    loop_note = (f"This announcement has now been heard {repeats + 1} times: the menu is going round in circles, "
                 "so do not press the same key again; choose another key, or the operator key when there is one.\n"
                 if repeats else "")
    prompt = (
        "You are an AI telephone assistant navigating an automated company IVR or PBX greeting.\n"
        f"Goal: {goal or 'Reach the requested person or representative'}\n"
        f"Known direct sub-extension/DTMF (if any): {target_dtmf or '(none)'}\n"
        f"Steps taken so far: {json.dumps(history[-6:], ensure_ascii=False)}\n"
        f"What was just heard on the remote line: {json.dumps(transcript, ensure_ascii=False)}\n\n"
        + loop_note +
        "Decide the next action and reply with JSON only:\n"
        '- {"action": "dtmf", "digits": "<keys>"} when the announcement mentions a menu key or asks for an extension.\n'
        '- {"action": "connected"} when a live human representative or target person has answered.\n'
        '- {"action": "voicemail"} when it is an answering machine or voicemail greeting (leave a message, after the tone).\n'
        '- {"action": "unreachable"} when the network says the number cannot be reached, is switched off or does not exist.\n'
        '- {"action": "wait"} when still ringing, hold music, or unclear announcement.\n'
    )
    cfg = app_cfg or {}
    raw = ""
    try:
        if cfg.get("llm_cloud"):
            raw = cloud_llm.answer_text(cfg["llm_cloud"], prompt)
    except Exception as e:
        log.warning("IVR LLM decision fallback (%s): %s", type(e).__name__, e)
        raw = ""
    if raw:
        return parse_ivr_decision(raw)
    # Deterministic fallback when no LLM is attached
    low = transcript.casefold()
    if any(k in low for k in _VOICEMAIL_WORDS):
        return {"action": "voicemail", "digits": ""}
    if any(k in low for k in _UNREACHABLE_WORDS):
        return {"action": "unreachable", "digits": ""}
    if target_dtmf and any(k in low for k in ("dahili", "extension", "tuşla", "hoş", "welcome")):
        return {"action": "dtmf", "digits": target_dtmf}
    if any(k in low for k in ("efendim", "buyurun", "nasıl yardımcı", "hello", "speaking", "alô", "alo")):
        return {"action": "connected", "digits": ""}
    return {"action": "wait", "digits": ""}


# Words of answering machines and network announcements (the fallback without a language model).
_VOICEMAIL_WORDS = ("sesli mesaj", "mesajınızı bırak", "mesaj bırak", "sinyal sesinden sonra", "bip sesinden sonra",
                    "leave a message", "leave your message", "after the tone", "after the beep", "voicemail",
                    "nachricht nach dem", "hinterlassen sie")
_UNREACHABLE_WORDS = ("ulaşılamıyor", "kapalı veya kapsama", "kapsama alanı dışında", "numara kullanılmamaktadır",
                      "cannot be reached", "is not available at the moment", "switched off", "does not exist",
                      "nicht erreichbar", "kein anschluss")
_WORD = re.compile(r"\w+", re.U)


def repeats_of(transcript: str, history: list[str]) -> int:
    """How often nearly the same announcement (word overlap >= 0.7) came back after keys were pressed: a menu
    going round in circles (the idea of LiveKit's IVR loop detection). `history`: the steps so far
    ("remote:<text>", "dtmf:<keys>"). An announcement that repeats while we only waited is a hold queue, not a loop."""
    words = set(_WORD.findall(transcript.casefold()))
    if len(words) < 4:
        return 0
    count = 0
    for i, step in enumerate(history):
        if not step.startswith("remote:"):
            continue
        other = set(_WORD.findall(step[7:].casefold()))
        pressed = any(s.startswith("dtmf:") for s in history[i + 1:])
        if pressed and other and len(words & other) / len(words | other) >= 0.7:
            count += 1
    return count


class OutboundJob:
    def __init__(
        self,
        target_number: str,
        requester_ext: str,
        target_dtmf: str = "",
        goal: str = "",
        app_id: int = 0,
        caller_call_uuid: str = "",
        mode: str = "callback",
        outbound_context: str = "from-internal-pbx",
        permission_group_id: int = 0,
    ) -> None:
        self.job_id = str(uuid_mod.uuid4())
        self.target_number = target_number
        self.requester_ext = requester_ext
        self.target_dtmf = target_dtmf
        self.goal = goal
        self.app_id = app_id
        self.caller_call_uuid = caller_call_uuid
        self.caller_channel_id = ""
        self.mode = mode if mode in ("wait", "callback") else "callback"
        self.outbound_context = _clean_outbound_context(outbound_context)
        self.permission_group_id = max(0, int(permission_group_id or 0))
        self.state = "dialing"
        self.detail = ""
        self.originated_id = ""
        self.outbound_channel_id = ""
        self.bridge_id = ""
        self.nav_uuid = ""
        self.callback_originated_id = ""
        self.bridge_channel_id = ""
        self.destroyed_channels: set[str] = set()
        self.answered_ev = threading.Event()
        self.bridge_ev = threading.Event()
        self.ended_ev = threading.Event()
        self.created = time.time()

    def to_dict(self) -> dict[str, Any]:
        return {
            "job_id": self.job_id,
            "target_number": self.target_number,
            "requester_ext": self.requester_ext,
            "target_dtmf": self.target_dtmf,
            "goal": self.goal,
            "mode": self.mode,
            "state": self.state,
            "detail": self.detail,
        }


class OutboundNavigator:
    """Places outbound calls via ARI, listens/navigates IVR menus via DTMF, and bridges to requester."""

    def __init__(self, ari_manager: Any, call_registry: Any) -> None:
        self.ari = ari_manager
        self.calls = call_registry
        self._lock = threading.Lock()
        self._jobs: dict[str, OutboundJob] = {}
        self._recent_destroyed: dict[str, str] = {}

    def get_job(self, job_id: str) -> dict[str, Any] | None:
        with self._lock:
            job = self._jobs.get(job_id)
            return job.to_dict() if job is not None else None

    def start_navigation(
        self,
        target_number: str,
        requester_ext: str,
        target_dtmf: str = "",
        goal: str = "",
        app_id: int = 0,
        caller_call_uuid: str = "",
        mode: str = "callback",
        outbound_context: str = "from-internal-pbx",
        permission_group_id: int = 0,
    ) -> dict[str, Any]:
        clean_num = _clean_number(target_number)
        clean_ext = _clean_ext(requester_ext)
        clean_dtmf = _clean_dtmf(target_dtmf)
        if len(clean_num) < 2:
            return {"ok": False, "error": "Invalid target_number"}
        if len(clean_ext) < 2:
            return {"ok": False, "error": "Invalid requester_ext"}

        job = OutboundJob(
            target_number=clean_num,
            requester_ext=clean_ext,
            target_dtmf=clean_dtmf,
            goal=str(goal or "").strip()[:200],
            app_id=max(0, int(app_id or 0)),
            caller_call_uuid=str(caller_call_uuid or "").strip(),
            mode=mode,
            outbound_context=outbound_context,
            permission_group_id=permission_group_id,
        )
        if job.mode == "wait" and job.caller_call_uuid and hasattr(self.ari, "get_caller_channel_id"):
            job.caller_channel_id = str(self.ari.get_caller_channel_id(job.caller_call_uuid) or "")
        with self._lock:
            active = [
                existing for existing in self._jobs.values()
                if existing.state not in ("failed", "completed") and not existing.ended_ev.is_set()
            ]
            if len(active) >= MAX_ACTIVE_JOBS:
                return {"ok": False, "error": "Too many active outbound navigation calls"}
            if sum(1 for existing in active if existing.requester_ext == clean_ext) >= MAX_PER_EXT_JOBS:
                return {"ok": False, "error": "An outbound navigation call is already active for this extension"}
            self._jobs[job.job_id] = job
            # Keep memory bounded to last 200 jobs, evicting only finished jobs.
            if len(self._jobs) > 200:
                finished = [
                    jid for jid, existing in self._jobs.items()
                    if jid != job.job_id and (existing.state in ("failed", "completed") or existing.ended_ev.is_set())
                ]
                for jid in finished[: len(self._jobs) - 200]:
                    self._jobs.pop(jid, None)

        threading.Thread(target=self._run_job, args=(job,), name=f"outnav-{job.job_id[:8]}", daemon=True).start()
        return {
            "ok": True,
            "job_id": job.job_id,
            "status": job.state,
            "message": f"Dialing {clean_num}" + (f" (ext/dtmf {clean_dtmf})" if clean_dtmf else "") + f" for {clean_ext} ({job.mode}).",
        }

    def cleanup_stale(self, live_ids: set[str]) -> None:
        """Unblock bridged/active jobs whose channels vanished during an ARI WS disconnect."""
        with self._lock:
            for job in self._jobs.values():
                if job.ended_ev.is_set():
                    continue
                tracked = [cid for cid in (job.outbound_channel_id, job.bridge_channel_id, job.caller_channel_id) if cid]
                if tracked and not any(cid in live_ids for cid in tracked):
                    if job.state == "bridged":
                        job.state = "completed"
                    elif job.state not in ("failed", "completed"):
                        job.state = "failed"
                        job.detail = job.detail or "Channel ended during ARI reconnect"
                    job.answered_ev.set()
                    job.bridge_ev.set()
                    job.ended_ev.set()

    def on_ari_event(self, event: dict[str, Any]) -> None:
        etype = str(event.get("type") or "")
        ch = event.get("channel") or {}
        ch_id = str(ch.get("id") or "")
        args = [str(a) for a in (event.get("args") or [])]

        if etype == "StasisStart" and len(args) >= 2:
            kind, job_id = args[0], args[1]
            with self._lock:
                job = self._jobs.get(job_id)
                if job is None:
                    return
                if kind == "outbound_nav":
                    job.outbound_channel_id = ch_id
                    job.state = "answered"
                    job.answered_ev.set()
                elif kind == "outbound_bridge":
                    job.bridge_channel_id = ch_id
                    job.bridge_ev.set()
            return

        if etype == "ChannelStateChange" and ch_id:
            # Wait for StasisStart before marking the channel ready for bridge addChannel.
            return

        if etype == "ChannelDestroyed" and ch_id:
            cause_txt = str(event.get("cause_txt") or event.get("cause") or "disconnected")
            with self._lock:
                self._recent_destroyed[ch_id] = cause_txt
                if len(self._recent_destroyed) > 200:
                    self._recent_destroyed.pop(next(iter(self._recent_destroyed)), None)
                for j in self._jobs.values():
                    if ch_id in (j.originated_id, j.outbound_channel_id):
                        j.destroyed_channels.add(ch_id)
                        if not j.answered_ev.is_set():
                            j.state = "failed"
                            j.detail = f"Call not answered ({cause_txt})"
                            j.answered_ev.set()
                        j.bridge_ev.set()
                        j.ended_ev.set()
                    elif ch_id in (j.callback_originated_id, j.bridge_channel_id, j.caller_channel_id):
                        j.destroyed_channels.add(ch_id)
                        if not j.answered_ev.is_set():
                            j.state = "failed"
                            j.detail = f"Caller disconnected ({cause_txt})"
                            j.answered_ev.set()
                        if ch_id in (j.callback_originated_id, j.bridge_channel_id):
                            j.bridge_ev.set()
                        j.ended_ev.set()

    def _transcribe(self, cfg: dict[str, Any], pcm: bytes) -> str:
        if not pcm:
            return ""
        try:
            stt_model = str(cfg.get("stt_model") or "")
            if stt_model.startswith("cloud:") and cfg.get("stt_cloud"):
                pcm16k, _ = pcm16_from_wav(wav_bytes(pcm, SAMPLE_RATE))
                return str(cloud_stt.transcribe(cfg["stt_cloud"], wav_bytes(pcm16k, 16000)) or "").strip()
            if stt_model and not stt_model.startswith("cloud:") and getattr(self.calls, "manager", None) is not None:
                lang = str(cfg.get("language") or "")
                res = self.calls.manager.transcribe(stt_model, wav_bytes(pcm, SAMPLE_RATE), lang=lang)
                text = res.get("text", "") if isinstance(res, dict) else str(res or "")
                return str(text).strip()
        except Exception as e:
            log.debug("outbound transcribe failed: %s", e)
        return ""

    def _wait_audio_turn(self, q: queue.Queue[Any], listen_seconds: float, stop_ev: threading.Event) -> bytes:
        listener = Listener(listen_seconds)
        started = time.monotonic()
        wall_limit = started + listen_seconds + 1.5
        reason = None
        while reason is None and not stop_ev.is_set():
            try:
                kind, at, data = q.get(timeout=0.05)
            except queue.Empty:
                if time.monotonic() > wall_limit:
                    break
                continue
            if kind == "audio":
                reason = listener.feed(data, at)
        return listener.utterance() if listener.heard else b""

    @staticmethod
    def _drain_queue(q: queue.Queue[Any]) -> None:
        while True:
            try:
                q.get_nowait()
            except queue.Empty:
                break

    def _add_channel_with_retry(self, job: OutboundJob, bridge_id: str, channel_id: str, attempts: int = 15) -> None:
        for attempt in range(attempts):
            try:
                self.ari.client.add_channel(bridge_id, channel_id)
                return
            except Exception as add_err:
                msg = str(add_err)
                if ("not in Stasis" in msg or "422" in msg) and attempt < attempts - 1 and not job.ended_ev.is_set():
                    time.sleep(0.1)
                    continue
                raise

    def _run_job(self, job: OutboundJob) -> None:
        nav_session = None
        try:
            orig_kwargs: dict[str, Any] = {
                "endpoint": f"Local/{job.target_number}@{job.outbound_context}/n",
                "app": self.ari.app_name,
                "app_args": f"outbound_nav,{job.job_id}",
                "caller_id": job.requester_ext,
                "timeout": 35,
            }
            if job.permission_group_id > 0:
                orig_kwargs["variables"] = {"__PERMISSION_GROUP_ID": str(job.permission_group_id)}
            orig = self.ari.client.originate(**orig_kwargs)
            with self._lock:
                job.originated_id = str(orig.get("id") or "")
                if job.originated_id and job.originated_id in self._recent_destroyed:
                    cause_txt = self._recent_destroyed[job.originated_id]
                    job.destroyed_channels.add(job.originated_id)
                    if not job.answered_ev.is_set():
                        job.state = "failed"
                        job.detail = f"Call not answered ({cause_txt})"
                        job.answered_ev.set()
                    job.bridge_ev.set()
                    job.ended_ev.set()
            job.answered_ev.wait(timeout=38.0)
            if job.state != "answered" or not job.outbound_channel_id:
                job.state = "failed"
                if not job.detail:
                    job.detail = "No answer / timeout"
                log.info("outbound job %s failed before answer: %s", job.job_id, job.detail)
                return

            bridge = self.ari.client.create_bridge("mixing")
            job.bridge_id = str(bridge.get("id") or "")
            if not job.bridge_id:
                job.state = "failed"
                job.detail = "Could not create ARI bridge"
                return
            self._add_channel_with_retry(job, job.bridge_id, job.outbound_channel_id)

            app_cfg, _ = self.calls.apps.get(job.app_id) if job.app_id > 0 else (None, None)
            if app_cfg is not None and (not app_cfg.get("stt_model") or app_cfg.get("mode") == "realtime"):
                app_cfg = None
            if app_cfg is None and job.app_id == 0:
                for meta in self.calls.apps.list():
                    aid = int(meta.get("id") or 0)
                    cand, _ = self.calls.apps.get(aid)
                    if cand and cand.get("stt_model") and cand.get("mode") != "realtime":
                        app_cfg = cand
                        break

            # Attach listen-only AudioSocket to hear remote greeting/IVR
            nav_session = CallSession(job.app_id, "listen", job.target_number, job.requester_ext, job.job_id, kind="listen")
            nav_session.listen_q = queue.Queue(maxsize=500)
            job.nav_uuid = nav_session.uuid
            self.calls.register_listen_session(nav_session)
            self.ari.register_ext_channel(job.nav_uuid)
            self.ari.client.external_media(
                app=self.ari.app_name,
                external_host=f"{self.ari.audiosocket_host}:{self.ari.audiosocket_port}",
                fmt="slin",
                encapsulation="audiosocket",
                transport="tcp",
                channel_id=job.nav_uuid,
                data=job.nav_uuid,
            )
            self._add_channel_with_retry(job, job.bridge_id, job.nav_uuid)
            job.state = "navigating"
            give_up = ""

            if job.target_dtmf and not job.goal:
                # Direct sub-extension mode (e.g. AFM Mehmet Bey -> ext 1000): wait briefly for remote PBX greeting onset then dial
                self._wait_audio_turn(nav_session.listen_q, 2.2, job.ended_ev)
                if not job.ended_ev.is_set():
                    self.ari.client.send_dtmf(job.outbound_channel_id, job.target_dtmf)
                    job.detail = f"Dialed sub-extension {job.target_dtmf}"
                    time.sleep(1.2)
            elif job.goal or job.target_dtmf:
                if app_cfg is None:
                    give_up = "No speech-to-text configuration available for IVR navigation"
                else:
                    history: list[str] = []
                    silent_turns = 0
                    sent_initial_dtmf = False
                    connected = False
                    for _step in range(6):
                        if job.ended_ev.is_set():
                            break
                        self._drain_queue(nav_session.listen_q)
                        pcm = self._wait_audio_turn(nav_session.listen_q, 10.0, job.ended_ev)
                        if job.ended_ev.is_set():
                            break
                        if not pcm:
                            silent_turns += 1
                            if job.target_dtmf and not sent_initial_dtmf:
                                self.ari.client.send_dtmf(job.outbound_channel_id, job.target_dtmf)
                                history.append(f"dtmf:{job.target_dtmf}")
                                sent_initial_dtmf = True
                                continue
                            if silent_turns >= 2:
                                break
                            continue
                        silent_turns = 0
                        transcript = self._transcribe(app_cfg, pcm)
                        if not transcript:
                            continue
                        repeats = repeats_of(transcript, history)
                        history.append(f"remote:{transcript}")
                        if repeats > MAX_MENU_REPEATS:
                            give_up = "The menu kept repeating itself: nobody reached"
                            break
                        decision = decide_ivr_action(
                            app_cfg, transcript, job.goal,
                            "" if sent_initial_dtmf else job.target_dtmf,
                            history, app_id=job.app_id, repeats=repeats,
                        )
                        if decision["action"] in ("voicemail", "unreachable"):
                            give_up = ("Answering machine: nobody to connect" if decision["action"] == "voicemail"
                                       else "The number cannot be reached")
                            break
                        if decision["action"] == "dtmf" and decision["digits"]:
                            self.ari.client.send_dtmf(job.outbound_channel_id, decision["digits"])
                            history.append(f"dtmf:{decision['digits']}")
                            if decision["digits"] == job.target_dtmf:
                                sent_initial_dtmf = True
                            time.sleep(0.8)
                        elif decision["action"] == "connected":
                            job.detail = "Representative connected"
                            connected = True
                            break
                    if not give_up and not connected and not job.ended_ev.is_set():
                        give_up = "Could not reach a live representative after navigating IVR"

            # Tear down listener leg before bridging requester
            self._detach_nav_listener(job, nav_session)
            nav_session = None
            if give_up:
                if job.mode == "wait":
                    with self._lock:
                        job.caller_channel_id = ""
                job.state = "failed"
                job.detail = give_up
                log.info("outbound job %s: %s", job.job_id, give_up)
                return
            if job.ended_ev.is_set():
                job.state = "failed"
                job.detail = job.detail or "Remote party disconnected before bridge"
                return

            job.state = "bridging"
            rebridged = False
            if job.mode == "wait" and job.caller_call_uuid:
                if not job.caller_channel_id and hasattr(self.ari, "get_caller_channel_id"):
                    with self._lock:
                        job.caller_channel_id = str(self.ari.get_caller_channel_id(job.caller_call_uuid) or "")
                try:
                    rebridged = bool(self.ari.rebridge_caller(job.caller_call_uuid, job.bridge_id))
                except Exception as rb_err:
                    log.warning("outbound job %s rebridge_caller failed: %s", job.job_id, rb_err)
                    rebridged = False
            if rebridged:
                job.state = "bridged"
                job.detail = job.detail or "Hot-bridged waiting caller"
            else:
                if job.mode == "wait":
                    with self._lock:
                        job.caller_channel_id = ""
                orig_cb = self.ari.client.originate(
                    endpoint=f"Local/{job.requester_ext}@from-internal-pbx/n",
                    app=self.ari.app_name,
                    app_args=f"outbound_bridge,{job.job_id}",
                    caller_id=f"AI Aktarim <{job.target_number}>",
                    timeout=30,
                )
                with self._lock:
                    job.callback_originated_id = str(orig_cb.get("id") or "")
                    if job.callback_originated_id and job.callback_originated_id in self._recent_destroyed:
                        cause_txt = self._recent_destroyed[job.callback_originated_id]
                        job.destroyed_channels.add(job.callback_originated_id)
                        job.detail = job.detail or f"Callback failed ({cause_txt})"
                        job.bridge_ev.set()
                        job.ended_ev.set()
                    elif job.ended_ev.is_set():
                        job.bridge_ev.set()
                if not job.ended_ev.is_set():
                    job.bridge_ev.wait(timeout=32.0)
                if job.bridge_channel_id and not job.ended_ev.is_set():
                    self._add_channel_with_retry(job, job.bridge_id, job.bridge_channel_id)
                    job.state = "bridged"
                    job.detail = job.detail or f"Callback bridged to {job.requester_ext}"
                else:
                    job.state = "failed"
                    job.detail = job.detail or "Requester did not answer callback"

            if job.state == "bridged":
                job.ended_ev.wait(timeout=7200.0)
                if job.state == "bridged":
                    job.state = "completed"
        except Exception as e:
            log.warning("outbound job %s error: %s", job.job_id, e)
            job.state = "failed"
            job.detail = str(e)[:150]
        finally:
            if nav_session is not None:
                self._detach_nav_listener(job, nav_session)
            if job.bridge_id:
                try:
                    self.ari.client.destroy_bridge(job.bridge_id)
                except Exception:
                    pass
            with self._lock:
                hangup_candidates = [
                    job.originated_id,
                    job.outbound_channel_id,
                    job.callback_originated_id,
                    job.bridge_channel_id,
                ]
                if job.mode != "wait" or job.state in ("bridged", "completed"):
                    hangup_candidates.append(job.caller_channel_id)
                hangup_ids = [
                    cid for cid in dict.fromkeys(hangup_candidates)
                    if cid and cid not in job.destroyed_channels
                ]
            for cid in hangup_ids:
                try:
                    self.ari.client.hangup(cid)
                except Exception:
                    pass

    def _detach_nav_listener(self, job: OutboundJob, nav_session: Any) -> None:
        try:
            self.calls.finish(nav_session, "done")
        except Exception:
            pass
        if job.nav_uuid:
            self.ari.unregister_ext_channel(job.nav_uuid)
            try:
                self.ari.client.remove_channel(job.bridge_id, job.nav_uuid)
            except Exception:
                pass
            try:
                self.ari.client.hangup(job.nav_uuid)
            except Exception:
                pass
