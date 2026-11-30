// Build against the vendor's Linux NetSDK headers and library.
#include "dhnetsdk.h"
#include <array>
#include <atomic>
#include <chrono>
#include <ctime>
#include <fstream>
#include <iostream>
#include <string>
#include <thread>

namespace {
constexpr std::time_t clock_margin = 5;
constexpr auto max_bytes = 256 * 1024 * 1024;
std::atomic<bool> finished{false};

void CALLBACK on_progress(LLONG, DWORD, DWORD received, LDWORD) {
    if (received == static_cast<DWORD>(-1)) finished.store(true);
}

NET_TIME device_time(std::time_t unix_time) {
    std::tm local{};
    if (!localtime_r(&unix_time, &local)) return {};
    NET_TIME result{};
    result.dwYear = local.tm_year + 1900;
    result.dwMonth = local.tm_mon + 1;
    result.dwDay = local.tm_mday;
    result.dwHour = local.tm_hour;
    result.dwMinute = local.tm_min;
    result.dwSecond = local.tm_sec;
    return result;
}

bool equal_time(const NET_TIME& a, const NET_TIME& b) {
    return a.dwYear == b.dwYear && a.dwMonth == b.dwMonth && a.dwDay == b.dwDay
        && a.dwHour == b.dwHour && a.dwMinute == b.dwMinute && a.dwSecond == b.dwSecond;
}

std::time_t epoch(const NET_TIME& time) {
    if (time.dwYear < 2000 || time.dwYear > 2200) return 0;
    std::time_t result = 0;
    for (const int dst : {0, 1}) {
        std::tm local{};
        local.tm_year = static_cast<int>(time.dwYear) - 1900;
        local.tm_mon = static_cast<int>(time.dwMonth) - 1;
        local.tm_mday = time.dwDay;
        local.tm_hour = time.dwHour;
        local.tm_min = time.dwMinute;
        local.tm_sec = time.dwSecond;
        local.tm_isdst = dst;
        const auto candidate = std::mktime(&local);
        if (candidate > 0 && equal_time(time, device_time(candidate))) {
            if (result && result != candidate) return 0; // Ambiguous local time.
            result = candidate;
        }
    }
    return result;
}

bool download(LLONG login, NET_RECORDFILE_INFO& record, char* output) {
    const auto handle = CLIENT_DownloadByRecordFile(login, &record, output, on_progress, 0);
    if (!handle) return false;
    const auto until = std::chrono::steady_clock::now() + std::chrono::seconds(38);
    while (!finished.load() && std::chrono::steady_clock::now() < until) {
        std::ifstream partial(output, std::ios::binary | std::ios::ate);
        if (partial && partial.tellg() > max_bytes) break;
        std::this_thread::sleep_for(std::chrono::milliseconds(100));
    }
    const bool complete = finished.load();
    CLIENT_StopDownload(handle);
    std::ifstream file(output, std::ios::binary | std::ios::ate);
    return complete && file && file.tellg() > 0 && file.tellg() <= max_bytes;
}
}

int main(int argc, char** argv) {
    const bool list = argc == 5 && std::string(argv[1]) == "list";
    const bool video = argc == 6 && std::string(argv[1]) == "video";
    if (!list && !video) return 2;

    std::string host, port, username, password;
    if (!std::getline(std::cin, host) || !std::getline(std::cin, port)
        || !std::getline(std::cin, username) || !std::getline(std::cin, password)) return 2;
    const int channel = std::stoi(argv[2]) - 1;
    const std::time_t from = std::stoll(argv[3]);
    const std::time_t to = std::stoll(argv[4]);
    if (channel < 0 || from <= 0 || to <= from) return 2;

    if (!CLIENT_Init(nullptr, 0)) return 3;
    CLIENT_SetConnectTime(3000, 1);
    NET_DEVICEINFO_Ex device{};
    int error = 0;
    const auto login = CLIENT_LoginEx2(host.data(), std::stoi(port), username.data(),
        password.data(), EM_LOGIN_SPEC_CAP_TCP, nullptr, &device, &error);
    if (!login) {
        CLIENT_Cleanup();
        return 3;
    }

    NET_TIME clock{};
    const auto before = std::time(nullptr);
    const bool clock_ok = CLIENT_QueryDeviceTime(login, &clock, 2000);
    const auto after = std::time(nullptr);
    const auto recorder_now = epoch(clock);
    if (!clock_ok || recorder_now < after - clock_margin || recorder_now > before + clock_margin) {
        CLIENT_Logout(login);
        CLIENT_Cleanup();
        return 7;
    }
    auto start = device_time(from - clock_margin - 1);
    auto end = device_time(to + clock_margin + 1);
    std::array<NET_RECORDFILE_INFO, 512> records{};
    int count = 0;
    const bool found = CLIENT_QueryRecordFile(login, channel, 0, &start, &end, nullptr,
        records.data(), sizeof(records), &count, 5000, 1);
    int status = found && count >= 0 && count < static_cast<int>(records.size()) ? 0 : 4;
    if (status == 0) {
        if (video) status = 5;
        const auto now = std::time(nullptr);
        for (int i = 0; i < count; ++i) {
            auto& entry = records[i];
            if (entry.ch != static_cast<DWORD>(channel)) continue;
            const auto reported_start = epoch(entry.starttime);
            const auto reported_end = epoch(entry.endtime);
            if (!reported_start || !reported_end) continue;
            const auto first = reported_start - clock_margin;
            const auto last = reported_end + clock_margin + 1; // Include the final reported second.
            if (first <= 0 || last <= first || last - first > 3600 || last > now - 5) continue;
            if (list && first < to && last > from) {
                std::cout << first << '-' << last << '\n';
            } else if (video && first == from && last == to) {
                status = download(login, entry, argv[5]) ? 0 : 6;
                break;
            }
        }
    }
    CLIENT_Logout(login);
    CLIENT_Cleanup();
    return status;
}
