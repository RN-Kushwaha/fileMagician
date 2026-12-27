/** Categorized vector icons from the existing Lucide bundle. */
import {
    Activity, AppWindow, PanelTop, PanelLeft, PanelsTopLeft, LayoutGrid, LayoutList, ListChecks, Menu, Command, Navigation, Pointer, MousePointer2, MoveDiagonal, Expand, Minimize2, Maximize2, SlidersHorizontal, ToggleLeft, ToggleRight, Focus, CircleGauge,
    Archive, Clipboard, ClipboardCheck, ClipboardList, Files, FilePlus, FileSearch, FileSpreadsheet, FileArchive, FolderOpen, FolderPlus, FolderTree, NotebookPen, BookOpen, Save, Copy, ScanLine, Trash2,
    Contact, AtSign, MessageCircleMore, MessageSquareQuote, MessagesSquare, MailOpen, Inbox, Megaphone, Radio, Podcast, Speaker, Ear, Hand, Handshake, PersonStanding, UserRoundPlus, UsersRound, Captions,
    Binary, Braces, Bug, Container, Cpu, HardDrive, Network, CircuitBoard, Layers, Link2Off, GitBranch, GitCommitHorizontal, GitPullRequest, Cable, CloudUpload, Webhook, PackageCheck, Router,
    Receipt, BadgeDollarSign, Banknote, Wallet, Coins, Barcode, QrCode, Package, Truck, ShoppingBasket, Percent, Ticket, TicketPercent, ChartColumnIncreasing, ChartNoAxesCombined, Presentation, Calculator, Landmark,
    MapPinned, Signpost, Navigation2, Building2, Tent, Hotel, HousePlug, Factory, Warehouse, Bus, Ship, CarFront, Route, Fuel, ParkingMeter, Luggage, Milestone,
    Trees, Sprout, Clover, Shell, Fish, Bird, Cat, Dog, PawPrint, BugPlay, Sunrise, Sunset, CloudLightning, Tornado, Droplets, ThermometerSun, Binoculars,
    Aperture, AudioLines, Clapperboard, Film, GalleryHorizontal, ImagePlus, Images, Music2, Music4, MonitorPlay, Music3, RadioTower, SlidersVertical, VolumeOff, VolumeX, PlaySquare, VideoOff,
    Cross, HeartPulse, Stethoscope, Syringe, Pill, Bandage, FireExtinguisher, HardHat, ShieldPlus, Siren, BadgeCheck, Accessibility, Fingerprint, ScanFace, LockKeyhole, LifeBuoy,
} from 'lucide';
import { extendedIcons } from './extendedIcons.js';

export const iconCollections = [
    ["Interface", {
        Activity, AppWindow, PanelTop, PanelLeft, PanelsTopLeft, LayoutGrid, LayoutList, ListChecks, Menu, Command, Navigation, Pointer, MousePointer2, MoveDiagonal, Expand, Minimize2, Maximize2, SlidersHorizontal, ToggleLeft, ToggleRight, Focus, CircleGauge,
    }],
    ["Files", {
        Archive, Clipboard, ClipboardCheck, ClipboardList, Files, FilePlus, FileSearch, FileSpreadsheet, FileArchive, FolderOpen, FolderPlus, FolderTree, NotebookPen, BookOpen, Save, Copy, ScanLine, Trash2,
    }],
    ["Communication", {
        Contact, AtSign, MessageCircleMore, MessageSquareQuote, MessagesSquare, MailOpen, Inbox, Megaphone, Radio, Podcast, Speaker, Ear, Hand, Handshake, PersonStanding, UserRoundPlus, UsersRound, Captions,
    }],
    ["Development", {
        Binary, Braces, Bug, Container, Cpu, HardDrive, Network, CircuitBoard, Layers, Link2Off, GitBranch, GitCommitHorizontal, GitPullRequest, Cable, CloudUpload, Webhook, PackageCheck, Router,
    }],
    ["Commerce", {
        Receipt, BadgeDollarSign, Banknote, Wallet, Coins, Barcode, QrCode, Package, Truck, ShoppingBasket, Percent, Ticket, TicketPercent, ChartColumnIncreasing, ChartNoAxesCombined, Presentation, Calculator, Landmark,
    }],
    ["Places", {
        MapPinned, Signpost, Navigation2, Building2, Tent, Hotel, HousePlug, Factory, Warehouse, Bus, Ship, CarFront, Route, Fuel, ParkingMeter, Luggage, Milestone,
    }],
    ["Nature", {
        Trees, Sprout, Clover, Shell, Fish, Bird, Cat, Dog, PawPrint, BugPlay, Sunrise, Sunset, CloudLightning, Tornado, Droplets, ThermometerSun, Binoculars,
    }],
    ["Media", {
        Aperture, AudioLines, Clapperboard, Film, GalleryHorizontal, ImagePlus, Images, Music2, Music4, MonitorPlay, Music3, RadioTower, SlidersVertical, VolumeOff, VolumeX, PlaySquare, VideoOff,
    }],
    ["Safety", {
        Cross, HeartPulse, Stethoscope, Syringe, Pill, Bandage, FireExtinguisher, HardHat, ShieldPlus, Siren, BadgeCheck, Accessibility, Fingerprint, ScanFace, LockKeyhole, LifeBuoy,
    }],
    ...extendedIcons,
].flatMap(([category, icons]) => Object.entries(icons).map(([key, icon]) => ({
    key, name:key.replace(/([a-z0-9])([A-Z])/g, '$1 $2').replace(/([a-z])([0-9])/g, '$1 $2'), category, icon,
})));
